<?php

declare(strict_types=1);

namespace Prosper202\Lpo;

/**
 * The signed click context (t202ctx) for one click, for each place that hands
 * it to the Landing Page Optimizer: rtr.php appends it to a rotator's landing
 * page URL, and the landing page script (record_simple.php, record_adv.php)
 * sets it in the tracking202ctx cookie beside tracking202subid, so a visit
 * that came straight to the page carries its traffic source too.
 *
 * The token is optional everywhere: an account that is not paired, a pref row
 * that cannot be read or a key that is not cached yet mints none.
 */
final class ClickContext
{
    /** The cookie the landing page script sets, read by the Maxx loader. */
    public const COOKIE = 'tracking202ctx';

    /** Seconds the pref row stays cached; lpo_ctx_pref_cache_bust() drops it sooner. */
    private const PREF_TTL = 180;

    /**
     * The pref row's SELECT. Its text is the cache key's subject, so
     * lpo_ctx_pref_cache_bust() builds the key from this same function.
     */
    public static function prefSql(int $userId): string
    {
        return "SELECT lpo_status, lpo_bridge_config, lpo_ctx_kw FROM 202_users_pref WHERE user_id='" . $userId . "'";
    }

    public static function prefCacheKey(int $userId): string
    {
        return md5(self::prefSql($userId) . systemHash());
    }

    /**
     * The account's Landing Page Optimizer prefs, through the cache; null when
     * the account has no row.
     *
     * @return array<string, mixed>|null
     * @throws \RuntimeException when the row cannot be read (_mysqli_query()
     *         logged why, as on a schema from before the Landing Page Optimizer
     *         columns); every caller treats it as "no token"
     */
    public static function readPref(\mysqli $db, int $userId): ?array
    {
        $key = self::prefCacheKey($userId);
        if (!empty($GLOBALS['memcacheWorking'])) {
            $cached = $GLOBALS['memcache']->get($key);
            if ($cached !== false) {
                $pref = unserialize((string) $cached, ['allowed_classes' => false]);
                if (is_array($pref)) {
                    return $pref;
                }
            }
        }
        $result = _mysqli_query($db, self::prefSql($userId));
        if (!$result instanceof \mysqli_result) {
            throw new \RuntimeException('The Landing Page Optimizer settings could not be read');
        }
        $pref = $result->fetch_assoc();
        $result->free();
        if (!is_array($pref)) {
            return null;
        }
        if (!empty($GLOBALS['memcacheWorking'])) {
            setCache($key, serialize($pref), self::PREF_TTL);
        }

        return $pref;
    }

    /**
     * The raw 32-byte token key when the account's pairing is active and its
     * key is cached in lpo_bridge_config; null otherwise.
     *
     * @param array<string, mixed>|null $pref
     */
    public static function keyOf(?array $pref): ?string
    {
        if ($pref === null || ($pref['lpo_status'] ?? '') !== 'active') {
            return null;
        }
        $state = json_decode((string) ($pref['lpo_bridge_config'] ?? ''), true);
        $hex = is_array($state) && is_string($state['ctx_key'] ?? null) ? $state['ctx_key'] : '';
        if (preg_match('/^[0-9a-f]{64}$/', $hex) !== 1) {
            return null;
        }
        $key = hex2bin($hex);

        return $key === false ? null : $key;
    }

    /**
     * The token's claims for a click. Ids at or below 0 mean none and are left
     * out, as are empty texts; the keyword is left out when the account turned
     * keywords off (lpo_ctx_kw '0').
     *
     * @param array{acc?: int, cmp?: int, lp?: int, kw?: string, c1?: string, c2?: string, c3?: string, c4?: string, cc?: string} $click
     * @param array<string, mixed> $pref
     * @return array<string, int|string>
     */
    public static function claims(string $clickId, array $click, array $pref, int $now): array
    {
        $claims = ['v' => 1, 't' => $now, 'sid' => $clickId];
        foreach (['acc', 'cmp', 'lp'] as $id) {
            if (($click[$id] ?? 0) > 0) {
                $claims[$id] = (int) $click[$id];
            }
        }
        $keywords = (string) ($pref['lpo_ctx_kw'] ?? '1') !== '0';
        foreach (['kw', 'c1', 'c2', 'c3', 'c4', 'cc'] as $text) {
            $value = (string) ($click[$text] ?? '');
            if ($value === '' || ($text === 'kw' && !$keywords)) {
                continue;
            }
            $claims[$text] = $value;
        }

        return $claims;
    }

    /**
     * The tracking202ctx cookie for a click the landing page script just
     * recorded, as p202ClickCookieJs() takes it: none when the account mints
     * no token.
     *
     * @param array{acc?: int, cmp?: int, lp?: int, kw?: string, c1?: string, c2?: string, c3?: string, c4?: string, cc?: string} $click
     * @return array<string, string>
     */
    public static function cookieFor(\mysqli $db, int $userId, string $clickId, array $click): array
    {
        $token = self::tokenFor($db, $userId, $clickId, $click);

        return $token === '' ? [] : [self::COOKIE => $token];
    }

    /**
     * The token for a click the landing page script just recorded, or '' when
     * the account mints none. Never throws: the script must answer whatever
     * happens here.
     *
     * @param array{acc?: int, cmp?: int, lp?: int, kw?: string, c1?: string, c2?: string, c3?: string, c4?: string, cc?: string} $click
     */
    public static function tokenFor(\mysqli $db, int $userId, string $clickId, array $click): string
    {
        try {
            $pref = self::readPref($db, $userId);
            $key = self::keyOf($pref);
            if ($pref === null || $key === null) {
                return '';
            }

            return CtxToken::mint(self::claims($clickId, $click, $pref, time()), $key);
        } catch (\Throwable $e) {
            error_log('p202 t202ctx: no token for click ' . $clickId . ': ' . $e->getMessage());

            return '';
        }
    }
}
