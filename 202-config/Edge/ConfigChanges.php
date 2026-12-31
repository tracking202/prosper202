<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Api\V3\Apps\Android\InstallTokenKey;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Notes that something the edge redirects from (EdgeSnapshot) is about to
 * change, for EdgeConfig to publish. No writer calls this: every statement
 * goes through Connection, the v3 statement helpers or _mysqli_query(), and
 * each of those reads what it is handed. A writer that goes round them is
 * what ConfigChangesReachTheEdgeTest refuses.
 *
 * The note is written before the statement, whose insert_id and
 * affected_rows its caller reads off the same handle. Inside a transaction
 * both commit together. With no edge key there is no note.
 */
final class ConfigChanges
{
    /** What EdgeSnapshot reads: the table, and the columns where most writes of it change nothing the edge has. */
    public const SOURCES = [
        '202_trackers' => null,
        '202_aff_campaigns' => null,
        '202_landing_pages' => null,
        '202_rotators' => null,
        '202_rotator_rules' => null,
        '202_rotator_rules_criteria' => null,
        '202_rotator_rules_redirects' => null,
        '202_ppc_accounts' => null,
        '202_users' => ['user_public_publisher_id'],
        '202_users_pref' => [
            'user_pref_privacy', 'user_pref_privacy_masking', 'user_pref_privacy_cookies', 'user_pref_privacy_consent',
            'user_pref_consent_signals', 'user_pref_consent_tools', 'user_pref_visitor_cookie_days', 'user_pref_dynamic_bid', 'user_keyword_searched_or_bidded', 'user_pref_referer_data',
            'maxmind_isp',
        ],
        '202_referral_settings' => null,
    ];

    /**
     * The edge's secret is there exactly while an edge is set up (EdgeKeys),
     * and, unlike its key's row, is written by no request the edge makes: the
     * INSERT … SELECT holds a lock on the row it reads until the caller commits.
     */
    private const NOTE = 'INSERT INTO `' . TableRegistry::EDGE_CONFIG_CHANGES . '` (changed_at) SELECT %d FROM DUAL WHERE EXISTS'
        . ' (SELECT 1 FROM `' . TableRegistry::DEPLOYMENT_SECRETS . "` WHERE secret_name = '" . InstallTokenKey::EDGE_SECRET_NAME . "')";

    /** @var \WeakMap<object, \mysqli>|null the prepared statements that change a source, with their handle */
    private static ?\WeakMap $prepared = null;

    private function __construct()
    {
    }

    /** Whether $sql writes something the edge redirects from. */
    public static function touches(string $sql): bool
    {
        $names = implode('|', array_keys(self::SOURCES));
        if (preg_match('/\b(?:' . $names . ')\b/i', $sql) !== 1) {
            return false;
        }
        $text = (string) preg_replace('~\A(?:\s+|\(|/\*.*?\*/|(?:--|#)[^\n]*\n)+~s', '', $sql);
        if (preg_match('/\A(INSERT|REPLACE|UPDATE|DELETE|TRUNCATE)\b/i', $text, $m) !== 1) {
            return false;
        }
        $verb = strtoupper($m[1]);
        // What is written stands before these; a source named after them is only read.
        $written = match ($verb) {
            'UPDATE' => (string) preg_replace('/\bSET\b.*\z/is', '', $text),
            'DELETE' => (string) preg_replace('/\bWHERE\b.*\z/is', '', $text),
            default => preg_match('/202_\w+/', $text, $first) === 1 ? $first[0] : '',
        };
        foreach (self::SOURCES as $table => $columns) {
            if (preg_match('/\b' . $table . '\b/i', $written) !== 1) {
                continue;
            }
            $whole = $columns === null || !in_array($verb, ['INSERT', 'UPDATE'], true);
            if ($whole || preg_match('/\b(?:' . implode('|', $columns) . ')\b/i', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Remembers a prepared statement that changes a source. */
    public static function prepared(\mysqli $db, object $stmt, string $sql): void
    {
        if (self::touches($sql)) {
            $prepared = self::$prepared ??= new \WeakMap();
            $prepared[$stmt] = $db;
        }
    }

    /** Before a prepared statement runs. */
    public static function beforeExecute(object $stmt): void
    {
        $db = self::$prepared[$stmt] ?? null;
        if ($db !== null) {
            self::note($db);
        }
    }

    /** Before a statement that is not prepared runs. */
    public static function beforeQuery(\mysqli $db, string $sql): void
    {
        if (self::touches($sql)) {
            self::note($db);
        }
    }

    /**
     * A note that cannot be written is logged and the change goes on:
     * EdgeConfig compares what it published with the tables every
     * CHECK_EVERY seconds. Not so for a lock error in a transaction, which
     * is the transaction's to answer (CLAUDE.md #34).
     */
    private static function note(\mysqli $db): void
    {
        try {
            if ($db->query(sprintf(self::NOTE, time())) === false) {
                throw new QueryException('Noting a change for the edge failed: ' . $db->error . ' [errno ' . $db->errno . ']');
            }

            return;
        } catch (\Throwable $e) {
            $failure = $e;
        }
        if (Connection::isMysqlError($failure, 1146, "doesn't exist")) {
            return; // an install or an upgrade that has not made the tables yet: no edge
        }
        if (Connection::isRetryableLockError($failure) && (new Connection($db))->inTransaction()) {
            throw $failure;
        }
        error_log('Prosper202 edge: a change to what it redirects from was not noted, so it can take '
            . intdiv(EdgeConfig::CHECK_EVERY, 60) . ' minutes to reach it: ' . $failure->getMessage());
    }
}
