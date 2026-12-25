<?php

declare(strict_types=1);

namespace Prosper202\Consent;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Identity\ConsentRefusal;

/**
 * What a click's visitor has answered about consent, kept with the click
 * (202_click_consent_states and, for a refusal, ConsentRefusal's table) and
 * copied onto each conversion as it is recorded
 * (202_conversion_logs.consent_state), so the ledger says what a sale was
 * made under after its click is gone.
 *
 * It is a record. What may be sent is asked again at every send
 * (Prosper202\Conversion\AdPlatformConsent), since a visitor can refuse
 * after they converted.
 */
final class ConsentState
{
    public const COLUMN = 'consent_state';
    public const GRANTED = 'granted';
    /** The account asks this visitor first, and they had not answered. */
    public const PENDING = 'pending';
    public const REFUSED = 'refused';
    /** No answer, and none was needed. */
    public const IMPLIED = 'implied';

    private function __construct()
    {
    }

    /** Keep a click's answer, inside the caller's transaction. A yes is not undone by a later visit that brings none. */
    public static function record(Connection $conn, int $clickId, ?string $state, int $at): void
    {
        if ($state === null) {
            return;
        }
        if ($state !== self::GRANTED && $state !== self::PENDING) {
            throw new \InvalidArgumentException('Not a state kept with a click: ' . $state);
        }
        if (!self::present($conn)) {
            return; // before the 1.9.83 upgrade
        }
        $stmt = $conn->prepareWrite(
            'INSERT INTO `' . TableRegistry::CLICK_CONSENT_STATES . '` (click_id, state, answered_at) VALUES (?, ?, ?)'
            . " ON DUPLICATE KEY UPDATE answered_at = IF(state = 'granted', answered_at, VALUES(answered_at)),"
            . " state = IF(state = 'granted', state, VALUES(state))"
        );
        $conn->bind($stmt, 'isi', [$clickId, $state, max(0, $at)]);
        $conn->executeUpdate($stmt);
    }

    /**
     * The click's state as a conversion recorded now carries it, or null
     * while the 1.9.83 upgrade has not made its storage. The caller holds the
     * click's lock.
     */
    public static function forConversion(Connection $conn, int $clickId, bool $requestRefused): ?string
    {
        if (!self::present($conn)) {
            return null;
        }
        if ($requestRefused) {
            return self::REFUSED;
        }
        $stmt = $conn->prepareWrite(
            'SELECT ' . ConsentRefusal::standsSql('?') . ' AS refused,'
            . ' (SELECT cs.state FROM 202_click_consent_states AS cs WHERE cs.click_id = ?) AS state'
        );
        $conn->bind($stmt, 'ii', [$clickId, $clickId]);
        $row = $conn->fetchOne($stmt);

        return match (true) {
            $row === null || (string) $row['refused'] !== '0' => self::REFUSED,
            default => $row['state'] ?? self::IMPLIED,
        };
    }

    /** @var \WeakMap<\mysqli, true>|null handles whose database was seen to have the storage */
    private static ?\WeakMap $present = null;

    /** Whether the 1.9.83 upgrade has made the table and the ledger's column; the column is reconciled last. */
    private static function present(Connection $conn): bool
    {
        $handle = $conn->writeConnection();
        if (isset(self::$present[$handle])) {
            return true;
        }
        try {
            $conn->prepareWrite('SELECT consent_state FROM 202_conversion_logs LIMIT 0')->close();
            $conn->prepareWrite('SELECT state FROM 202_click_consent_states LIMIT 0')->close();
        } catch (\RuntimeException $e) {
            for ($current = $e; $current !== null; $current = $current->getPrevious()) {
                if (Connection::isMysqlError($current, 1054, '') || Connection::isMysqlError($current, 1146, '')) {
                    return false;
                }
            }
            throw $e;
        }
        self::$present ??= new \WeakMap();
        self::$present[$handle] = true;

        return true;
    }
}
