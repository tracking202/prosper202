<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

/** Which browsers belong to one customer: by account, or by billing email. Only keyed hashes are stored. */
final class Identities
{
    const ACCOUNT = 'account';
    const EMAIL = 'email';

    /** @param int|string $value a WordPress user id or an email address; '' when there is nothing to hash */
    public static function hash(string $kind, $value): string
    {
        $value = $kind === self::EMAIL ? strtolower(trim((string) $value)) : (string) (int) $value;
        if ($value === '' || $value === '0') {
            return '';
        }
        return hash_hmac('sha256', $kind . ':' . $value, Settings::secret());
    }

    /** The account that has an address today, hashed; '' when none has. */
    public static function accountOf(string $email): string
    {
        $user = trim($email) === '' ? false : get_user_by('email', trim($email));
        return $user ? self::hash(self::ACCOUNT, $user->ID) : '';
    }

    /** @throws \RuntimeException when the link could not be stored */
    public static function link(string $kind, string $hash, string $visitor): void
    {
        global $wpdb;
        if ($hash === '' || $visitor === '') {
            return;
        }
        $done = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (kind, hash, visitor, seen_gmt) VALUES (%s, %s, %s, %s) ON DUPLICATE KEY UPDATE seen_gmt = VALUES(seen_gmt)',
            Schema::table('identities'),
            $kind,
            $hash,
            $visitor,
            gmdate('Y-m-d H:i:s')
        ));
        if ($done === false) {
            throw DatabaseError::after('linking a browser to its customer');
        }
    }

    /**
     * Whether a browser is known as that of any of these.
     *
     * @param string[] $hashes accounts' or addresses'
     * @throws \RuntimeException when the read failed
     */
    public static function isLinked(string $visitor, array $hashes): bool
    {
        global $wpdb;
        $hashes = array_values(array_filter($hashes, 'strlen'));
        if (!$hashes) {
            return false;
        }
        $found = $wpdb->get_var($wpdb->prepare('SELECT identity_id FROM %i WHERE visitor = %s AND hash IN (' . implode(', ', array_fill(0, count($hashes), '%s')) . ') LIMIT 1', array_merge(array(Schema::table('identities'), $visitor), $hashes)));
        if ($wpdb->last_error !== '') {
            throw DatabaseError::after('reading whose a browser is');
        }
        return $found !== null;
    }

    /**
     * @return string[] the browsers seen with this customer, latest first
     * @throws \RuntimeException when the read failed
     */
    public static function visitors(string $kind, string $hash, int $limit = 50): array
    {
        global $wpdb;
        if ($hash === '') {
            return array();
        }
        $found = $wpdb->get_col($wpdb->prepare('SELECT visitor FROM %i WHERE kind = %s AND hash = %s ORDER BY seen_gmt DESC LIMIT %d', Schema::table('identities'), $kind, $hash, $limit));
        if ($wpdb->last_error !== '') {
            throw DatabaseError::after('reading a customer\'s browsers');
        }
        return $found;
    }
}
