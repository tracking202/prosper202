<?php

declare(strict_types=1);

namespace Prosper202\Http;

use Prosper202\Database\Connection;

/**
 * The privacy settings that govern an account's visitors, one per purpose
 * (PrivacySwitches; forAccount() answers the strictest of them): for each,
 * the strictest of the install's (the first account's, user 1)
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
        return self::switchesOrFail($conn, $ownerId, $current)->overall();
    }

    /** The setting that governs one purpose: 'all' when it cannot be read. */
    public static function forPurpose(
        Connection $conn,
        ?int $ownerId,
        PrivacyPurpose $purpose,
        bool $current = false
    ): string {
        return self::switches($conn, $ownerId, $current)->of($purpose);
    }

    /** The switches that govern an account's visitors, every one 'all' when they cannot be read. */
    public static function switches(Connection $conn, ?int $ownerId, bool $current = false): PrivacySwitches
    {
        try {
            return self::switchesOrFail($conn, $ownerId, $current);
        } catch (\Throwable $e) {
            error_log('p202 privacy: user_pref_privacy could not be read (' . $e->getMessage() . '); holding back');

            return PrivacySwitches::uniform('all');
        }
    }

    /** switches(), but a failed read throws (forAccountOrFail()). */
    public static function switchesOrFail(Connection $conn, ?int $ownerId, bool $current = false): PrivacySwitches
    {
        return self::rulesOrFail($conn, $ownerId, $current)->switches;
    }

    /** Every rule for an account's visitors, holding everyone back when they cannot be read. */
    public static function rules(Connection $conn, ?int $ownerId): PrivacyRules
    {
        try {
            return self::rulesOrFail($conn, $ownerId);
        } catch (\Throwable $e) {
            error_log('p202 privacy: user_pref_privacy could not be read (' . $e->getMessage() . '); holding back');

            return PrivacyRules::unreadable();
        }
    }

    /** rules(), but a failed read throws. */
    public static function rulesOrFail(Connection $conn, ?int $ownerId, bool $current = false): PrivacyRules
    {
        $ids = [self::INSTALL_USER_ID];
        if ($ownerId !== null && $ownerId > 0 && $ownerId !== self::INSTALL_USER_ID) {
            $ids[] = $ownerId;
        }
        // The whole row: naming the 1.9.83 columns would fail every read, and
        // so hold back every visitor, between a deploy and its upgrade.
        $sql = 'SELECT * FROM 202_users_pref WHERE user_id IN ('
            . implode(', ', array_fill(0, count($ids), '?')) . ')';
        // The final dispatch check may run after the transaction took a
        // snapshot. Read and hold the current preferences until it ends.
        $stmt = $current ? $conn->prepareWrite($sql . ' LOCK IN SHARE MODE') : $conn->prepareRead($sql);
        $conn->bind($stmt, str_repeat('i', count($ids)), $ids);
        $rows = $conn->fetchAll($stmt);

        $rules = [];
        foreach ($rows as $row) {
            foreach (['user_pref_privacy', ...PrivacyPurpose::columns()] as $column) {
                $value = $row[$column] ?? null;
                if (($value === null && $column !== 'user_pref_privacy') || in_array($value, self::SETTINGS, true)) {
                    continue;
                }
                error_log('p202 privacy: user ' . (string) ($row['user_id'] ?? '?') . '\'s ' . $column . ' is '
                    . var_export($value, true) . ', not one of ' . implode(', ', self::SETTINGS) . '; holding back');
            }
            $rules[(int) $row['user_id']] = PrivacyRules::fromRow($row);
        }
        $install = $rules[self::INSTALL_USER_ID] ?? PrivacyRules::unset();

        return ($rules[end($ids)] ?? PrivacyRules::unset())->under($install);
    }

    /**
     * $settings with its privacy columns replaced by the four a change to them
     * writes (PrivacySwitches::changedBy()), or as it is when it names none.
     * Call it in the transaction that writes them: it locks the row it reads.
     *
     * @param array<string, int|string> $settings 202_users_pref column => value, each a valid one
     * @return array<string, int|string>
     * @throws \InvalidArgumentException when the privacy settings contradict each other
     */
    public static function withChangedColumns(Connection $conn, int $userId, array $settings): array
    {
        if (array_intersect(['user_pref_privacy', ...PrivacyPurpose::columns()], array_keys($settings)) === []) {
            return $settings;
        }
        $stmt = $conn->prepareWrite('SELECT * FROM 202_users_pref WHERE user_id = ? FOR UPDATE');
        $conn->bind($stmt, 'i', [$userId]);
        $row = $conn->fetchOne($stmt);

        return array_replace($settings, PrivacySwitches::fromRow($row ?? [])->changedBy($settings)->columns());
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
