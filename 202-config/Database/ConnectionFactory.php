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
    /** The statements of the samples' constructors, without their spaces (opensPlainly()). */
    private const PLAIN = '/\A(?:global(?:\$db(?:host|hostro|user|pass|name),?)+'
        . '|\$class=defined\(\'P202_DB_CLASS\'\)\?P202_DB_CLASS:(?:mysqli::class|\'mysqli\')'
        . '|@?\$this->_connection=new(?:\\\\?mysqli|\$class)\(\$dbhost,\$dbuser,\$dbpass,\$dbname\)'
        . '|@?\$this->_connectionro=new\\\\?mysqli\(\$dbhostro,\$dbuser,\$dbpass,\$dbname\))\z/';
    /** What sets a connection up beyond opening it. set_charset is not here: the character set is carried over. */
    private const SETS_A_CONNECTION_UP = [
        'query', 'real_query', 'multi_query', 'prepare', 'execute_query', 'options', 'set_opt', 'ssl_set', 'real_connect', 'init',
        'mysqli_query', 'mysqli_real_query', 'mysqli_multi_query', 'mysqli_prepare', 'mysqli_execute_query', 'mysqli_options',
        'mysqli_set_opt', 'mysqli_ssl_set', 'mysqli_real_connect', 'mysqli_init', '_mysqli_query',
    ];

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
     * Put the connection $open answers in place of the primary $database
     * holds, closing the old one first so that one is held at a time. Null,
     * with nothing changed, for a config class whose slot is not the samples'
     * `_connection`, or that sets its connection up itself (opensPlainly()). What $open throws is passed on, and the old connection
     * is then closed: the caller is out of a database, as if the first
     * connection had been refused.
     *
     * @template T of \mysqli
     * @param callable(): T $open
     * @return T|null
     */
    public static function replacePrimary(object $database, callable $open): ?\mysqli
    {
        if (!property_exists($database, '_connection') || !self::opensPlainly($database::class)) {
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
     * Whether the config class $class opens its connection from the host,
     * user, password and database alone, as every shipped sample does. Only
     * then is another opened from those four the same connection: TLS, a port
     * or a session setting the operator added would be lost without a word.
     *
     * Read from the source, before anything is connected. What is not
     * recognised is not plain.
     */
    public static function opensPlainly(string $class): bool
    {
        $constructor = class_exists($class, false) ? (new \ReflectionClass($class))->getConstructor() : null;
        $file = $constructor?->getFileName();
        $source = is_string($file) ? file_get_contents($file) : false;
        if ($constructor === null || $source === false) {
            return false;
        }
        $body = null;
        $code = [];
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }
            // Anywhere in the file: the setting up may follow the class.
            if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && in_array(strtolower(ltrim($token->text, '\\')), self::SETS_A_CONNECTION_UP, true)) {
                return false;
            }
            if ($token->line >= $constructor->getStartLine() && $token->line <= $constructor->getEndLine()) {
                $code[] = $token->text;
            }
        }
        if (preg_match('/__construct\(\)\{(.*?)\}/s', implode('', $code), $found) === 1) {
            $body = array_filter(explode(';', $found[1]), static fn (string $line): bool => $line !== '');
        }

        return $body !== null && array_filter($body, static fn (string $line): bool => preg_match(self::PLAIN, $line) !== 1) === []
            && preg_grep('/\A@?\$this->_connection=/', $body) !== [];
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
