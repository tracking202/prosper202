<?php

declare(strict_types=1);

namespace Api\V3;

/**
 * Application bootstrap — initializes config, provides DB connection.
 *
 * This is now a focused class: it handles initialization and DB access only.
 * Authentication lives in Auth. HTTP responses live in the router entry point.
 */
final class Bootstrap
{
    private static ?\mysqli $db = null;

    public static function init(): void
    {
        $root = dirname(__DIR__, 2);

        if (!defined('ROOT_PATH')) {
            define('ROOT_PATH', $root . '/');
        }
        if (!defined('CONFIG_PATH')) {
            define('CONFIG_PATH', $root . '/202-config');
        }

        $configFile = $root . '/202-config.php';
        if (!file_exists($configFile)) {
            throw new \RuntimeException('Configuration not found');
        }

        require_once $configFile;

        // 202-config.php assigns $dbhost/$dbuser/... at whatever scope includes
        // it. When this method is the first include, those land in local scope
        // and DB::getInstance()'s `global` lookups would find nothing — so
        // export them. (When index.php already required the config at file
        // scope, require_once is a no-op and the globals are already set.)
        foreach (['dbhost', 'dbhostro', 'dbuser', 'dbpass', 'dbname'] as $var) {
            if (isset($$var) && !isset($GLOBALS[$var])) {
                $GLOBALS[$var] = $$var;
            }
        }

        $authHelpers = $root . '/202-config/functions-auth.php';
        if (file_exists($authHelpers)) {
            require_once $authHelpers;
        }

        $autoload = $root . '/vendor/autoload.php';
        if (file_exists($autoload)) {
            require_once $autoload;
        }
    }

    public static function db(): \mysqli
    {
        if (self::$db !== null) {
            return self::$db;
        }

        try {
            $database = \DB::getInstance();
            $conn = $database->getConnection();
            if ($conn === null || $conn->connect_error) {
                throw new \RuntimeException('Database connection failed');
            }
            self::$db = $conn;
            return self::$db;
        } catch (\Exception) {
            throw new \RuntimeException('Database connection failed');
        }
    }

    /**
     * @param string $cacheControl Cache-Control to send. Defaults to
     *     no-store: an API response is not cacheable unless the endpoint
     *     says otherwise. A caller that sets the header itself before
     *     calling would have it REPLACED here (PHP's header() replaces by
     *     default), so a cacheable endpoint passes its directives in.
     */
    public static function jsonResponse(array $data, int $status = 200, string $cacheControl = 'no-store'): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: ' . $cacheControl);
        if ($status >= 400) {
            // Every error answer carries a documented code (ErrorCode).
            $data['code'] = ErrorCode::forBody($data, $status);
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = json_encode([
                'error' => true,
                'message' => 'Response encoding failed',
                'status' => 500,
                'code' => ErrorCode::SERVER_ERROR,
            ]);
            http_response_code(500);
        }
        echo $json;
    }

    public static function errorResponse(string $message, int $status = 400, array $extra = []): void
    {
        $body = array_merge(['error' => true, 'message' => $message, 'status' => $status], $extra);
        self::jsonResponse($body, $status);
    }

    /**
     * The answer to a 5xx while the database's schema is not this code's
     * version (the files deployed, the upgrade not run): the schema is the
     * likely cause, and /system/health still answers healthy. So is a queue
     * short of a table or a column on an install stamped this version before
     * they were added (Delivery\OutboxSchema). Null otherwise.
     */
    public static function pendingUpgrade(\mysqli $db): ?string
    {
        require_once dirname(__DIR__, 2) . '/202-config/version.php';

        $pending = \Prosper202\Database\SchemaVersion::pendingUpgrade($db, \PROSPER202_VERSION);
        try {
            return $pending ?? (\Prosper202\Delivery\OutboxSchema::needsRepair($db)
                ? 'the database needs an upgrade: the delivery queue lacks a table, a column or an index that this code'
                    . ' (version ' . \PROSPER202_VERSION . ') reads. Open 202-config/upgrade.php on the site (signed in) to upgrade it.'
                : null);
        } catch (\Throwable) {
            // Asked on an error path: what cannot be read claims no cause.
            return null;
        }
    }

    /** @internal */
    public static function resetDb(): void
    {
        self::$db = null;
    }
}
