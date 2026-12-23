<?php

declare(strict_types=1);

namespace Prosper202\Audit;

use Prosper202\Database\ConnectionFactory;

/**
 * Turns the audit log on for a request: from watch() on, the application's
 * connection is one that logs what it writes. The click path and the public
 * pixels do not call it; what they record is in the clicks, the conversion
 * ledger and the inbound log.
 */
final class AuditTrail
{
    private static bool $watching = false;

    /**
     * @param object $database what DB::getInstance() answers
     * @param \Closure(): AuditContext $context
     * @return \mysqli the connection to use from here on
     * @throws \Throwable when the database refuses the connection
     */
    public static function watch(object $database, \Closure $context): \mysqli
    {
        $held = $database->getConnection();
        if (!$held instanceof AuditedMysqli) {
            global $dbhost, $dbuser, $dbpass, $dbname;
            $held = ConnectionFactory::replacePrimary($database, static fn (): AuditedMysqli => new AuditedMysqli(
                (string) $dbhost,
                (string) $dbuser,
                (string) $dbpass,
                (string) $dbname
            )) ?? $held;
            ConnectionFactory::reset();
        }
        if (!$held instanceof AuditedMysqli) {
            // The operator's own DB class. The pages work; the log says it does not see them (isWatching()).
            self::sayNotLogged();

            return $held;
        }
        $held->watch($context);
        self::$watching = true;

        return $held;
    }

    /** watch() for a page or a worker: $script is its path from the install's root. */
    public static function watchPage(object $database, string $script): \mysqli
    {
        return self::watch($database, static fn (): AuditContext => self::pageContext($script));
    }

    /**
     * $db as one that logs, for the version 1 API: it connects as the click
     * path does, and only the requests that write come here.
     */
    public static function watched(\mysqli $db, AuditContext $context): \mysqli
    {
        global $dbhost, $dbuser, $dbpass, $dbname;
        if ($db instanceof AuditedMysqli) {
            return $db;
        }
        if (!ConnectionFactory::opensPlainly('DB')) {
            self::sayNotLogged();

            return $db;
        }
        $mode = $db->query('SELECT @@SESSION.sql_mode AS m');
        if ($mode === false) {
            throw new \RuntimeException('The session\'s sql_mode could not be read: ' . $db->error);
        }
        $sqlMode = (string) ($mode->fetch_assoc()['m'] ?? throw new \RuntimeException('The session has no sql_mode'));
        $audited = new AuditedMysqli((string) $dbhost, (string) $dbuser, (string) $dbpass, (string) $dbname);
        if (!$audited->set_charset($db->character_set_name())) {
            throw new \RuntimeException('The connection that keeps the audit log could not take the character set: ' . $audited->error);
        }
        if (!$audited->query("SET SESSION sql_mode = '" . $audited->real_escape_string($sqlMode) . "'")) {
            throw new \RuntimeException('The connection that keeps the audit log could not be set up: ' . $audited->error);
        }
        $audited->watch(static fn (): AuditContext => $context);

        return $audited;
    }

    private static function sayNotLogged(): void
    {
        error_log('p202: 202-config.php sets its database connection up in its own way, so it was left as it is and changes are'
            . ' not in the audit log. To log them, open the connection as the DB class in 202-config-sample.php does, with'
            . ' P202_DB_CLASS in place of mysqli.');
    }

    /** Whether this request's connection keeps the log. */
    public static function isWatching(): bool
    {
        return self::$watching;
    }

    /** Who a page's request is: its session, a worker on the command line, or nobody. */
    public static function pageContext(string $script): AuditContext
    {
        $path = '/' . ltrim(mb_scrub($script, 'UTF-8'), '/');
        $cron = str_starts_with(ltrim($path, '/'), '202-cronjobs/');
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return AuditContext::system(basename($path), $cron ? 'cron' : 'cli');
        }
        if ($cron) {
            // Pinged by a page or a scheduler: the work is the system's, whoever's browser asked.
            return AuditContext::system($path);
        }
        $person = (int) ($_SESSION['user_own_id'] ?? 0);
        if ($person === 0) {
            return new AuditContext(AuditContext::PUBLIC, 0, 0, '', 'ui', $path);
        }

        return new AuditContext(
            AuditContext::USER,
            $person,
            (int) ($_SESSION['user_id'] ?? $person),
            AuditContext::sessionRef((string) session_id()),
            'ui',
            $path
        );
    }
}
