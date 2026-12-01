<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * A cached destination's tokens, filled while the database is down (dl.php,
 * lp.php, off.php): no click is recorded, so [[subid]] is `p202`, the
 * install token is empty, and each of $names is its value as sent or
 * `p202<name>` when none was. Names match as written; the install token in
 * any case, as before.
 *
 * One pass: a value put into the URL is never read as template again, so a
 * visitor's c1 cannot complete a placeholder around it (`[[c[[c1]]]]` with
 * c1 `2` stays `[[c2]]`; invariants/click.md CLICK-04).
 */
final class CachedRedirectUrl
{
    private const INSTALL_TOKEN = '[[p202_install_token]]';

    private function __construct()
    {
    }

    /**
     * @param array<array-key, mixed> $query the request's query ($_GET)
     * @param list<string> $names
     */
    public static function fill(string $url, array $query, array $names): string
    {
        $values = ['[[subid]]' => 'p202'];
        foreach ($names as $name) {
            $sent = ClickRequest::text($query, $name);
            $values['[[' . $name . ']]'] = $sent !== '' ? rawurlencode($sent) : 'p202' . $name;
        }
        $pattern = '/(?i:' . preg_quote(self::INSTALL_TOKEN, '/') . ')|'
            . implode('|', array_map(static fn (string $p): string => preg_quote($p, '/'), array_keys($values))) . '/';
        $filled = preg_replace_callback(
            $pattern,
            static fn (array $m): string => strcasecmp($m[0], self::INSTALL_TOKEN) === 0 ? '' : $values[$m[0]],
            $url
        );
        if (!is_string($filled)) {
            throw new \RuntimeException('Filling a cached URL\'s tokens failed: ' . preg_last_error_msg());
        }

        return $filled;
    }
}
