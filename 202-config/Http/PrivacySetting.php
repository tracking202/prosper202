<?php

declare(strict_types=1);

namespace Prosper202\Http;

use Prosper202\Database\Connection;

/**
 * The privacy setting (user_pref_privacy) that governs an account's
 * visitors: the strictest of the install's (the first account's, user 1)
 * and the owning account's own, which every account sets on Personal
 * settings. The app intakes read it here; the click path reads the
 * install's in connect2.php's bootstrap and the owner's here once each
 * endpoint knows whose link was clicked (p202ApplyOwnerPrivacy()).
 *
 * The click path used to read the install's alone, whichever account's
 * tracker was clicked: an account that held back was overruled by an
 * install that did not (measured: an account set to 'all' had its clicks
 * stored unmasked, with every click cookie set, under an install set to
 * 'disabled'). Masking more is the safe direction.
 *
 * Read as the value it is, or as 'all' — hold back — when it cannot be read
 * (CLAUDE.md #11: a security value that cannot be parsed never resolves to
 * the most permissive reading): a failed query, or a stored value that is
 * not disabled, eu or all, logged by user id so the row can be found. An
 * account with no preferences row has set nothing, and counts as
 * 'disabled', as before 1.9.79. That is no longer the column's default
 * ('eu' since then, for a new account's row); every path that makes an
 * account makes the row in the same transaction, so one is missing only
 * where it was lost.
 */
final class PrivacySetting
{
    /** The account whose setting the click path applies (connect2.php). */
    public const INSTALL_USER_ID = 1;

    /** Weakest first. */
    public const SETTINGS = ['disabled', 'eu', 'all'];

    private function __construct()
    {
    }

    public static function forAccount(Connection $conn, ?int $ownerId, bool $current = false): string
    {
        try {
            return self::forAccountOrFail($conn, $ownerId, $current);
        } catch (\Throwable $e) {
            error_log('p202 privacy: user_pref_privacy could not be read (' . $e->getMessage() . '); holding back');

            return 'all';
        }
    }

    /**
     * forAccount(), but a failed read throws instead of holding back: for a
     * caller that can retry later rather than treat the failure as final.
     */
    public static function forAccountOrFail(Connection $conn, ?int $ownerId, bool $current = false): string
    {
        $ids = [self::INSTALL_USER_ID];
        if ($ownerId !== null && $ownerId > 0 && $ownerId !== self::INSTALL_USER_ID) {
            $ids[] = $ownerId;
        }
        $sql = 'SELECT user_id, user_pref_privacy FROM 202_users_pref WHERE user_id IN ('
            . implode(', ', array_fill(0, count($ids), '?')) . ')';
        // The final dispatch check may run after the transaction took a
        // snapshot. Read and hold the current preferences until it ends.
        $stmt = $current ? $conn->prepareWrite($sql . ' LOCK IN SHARE MODE') : $conn->prepareRead($sql);
        $conn->bind($stmt, str_repeat('i', count($ids)), $ids);
        $rows = $conn->fetchAll($stmt);

        $rank = array_flip(self::SETTINGS);
        $strictest = self::SETTINGS[0];
        foreach ($rows as $row) {
            $value = $row['user_pref_privacy'] ?? null;
            if (!is_string($value) || !isset($rank[$value])) {
                error_log('p202 privacy: user ' . (string) ($row['user_id'] ?? '?') . '\'s user_pref_privacy is '
                    . var_export($value, true) . ', not one of ' . implode(', ', self::SETTINGS) . '; holding back');

                return 'all';
            }
            if ($rank[$value] > $rank[$strictest]) {
                $strictest = $value;
            }
        }

        return $strictest;
    }

    /**
     * The strictest of several settings already read; anything that is not a
     * setting counts as 'all' (CLAUDE.md #11). With none given, 'all': no
     * setting was read, so nothing says the visitor may be tracked in full.
     */
    public static function strictest(mixed ...$settings): string
    {
        if ($settings === []) {
            return 'all';
        }
        $rank = array_flip(self::SETTINGS);
        $strictest = self::SETTINGS[0];
        foreach ($settings as $setting) {
            if (!is_string($setting) || !isset($rank[$setting])) {
                return 'all';
            }
            if ($rank[$setting] > $rank[$strictest]) {
                $strictest = $setting;
            }
        }

        return $strictest;
    }
}
