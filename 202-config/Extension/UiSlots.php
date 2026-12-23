<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Prosper202\Database\Connection;

/**
 * The pages an account's active extensions add to this install, one place
 * (slot) at a time.
 *
 * @phpstan-type Slot array{extension: string, installation_id: int, publisher: string, signed: bool, origin: string,
 *     slot: string, title: string, path: string, version: int, height: int}
 */
final class UiSlots
{
    private function __construct()
    {
    }

    /**
     * Every slot of every active extension. One not yet checked against this
     * core is checked first, so an upgrade never shows a page made for
     * another version of the bridge.
     *
     * @return list<Slot>
     */
    public static function ofAccount(Connection $conn, int $userId, int $now): array
    {
        $store = new ExtensionStore($conn);
        $rows = $store->all($userId);
        $sweep = null;
        $slots = [];
        foreach ($rows as $row) {
            if ($row['status'] !== ExtensionStore::ACTIVE) {
                continue;
            }
            if ($row['checked_for'] !== ExtensionLifecycle::coreIdentity()) {
                $sweep ??= CompatibilitySweep::forInstall($conn);
                if ($sweep->check($userId, (int) $row['installation_id'], $now) === 'quarantined') {
                    continue;
                }
            }
            try {
                $manifest = Manifest::parse((string) $row['manifest']);
            } catch (ExtensionProblem $e) {
                error_log('p202: extension ' . $row['extension_key'] . ' of user ' . $userId . ' is not shown: ' . $e->getMessage());
                continue;
            }
            foreach ($manifest->ui as $ui) {
                $slots[] = [
                    'extension' => $manifest->id,
                    'installation_id' => (int) $row['installation_id'],
                    'publisher' => $manifest->publisher,
                    'signed' => $row['signature'] !== null,
                    'origin' => $manifest->origin,
                ] + $ui;
            }
        }

        return $slots;
    }

    /**
     * Why an extension's page may not be framed by an install reached at
     * $installHost, or null. On the same host it would be sent this
     * install's session cookie (cookies know no port), and on a subdomain
     * its remember-me cookie, whose Domain is the install's host.
     */
    public static function hostRefusal(string $origin, string $installHost): ?string
    {
        $host = strtolower(rtrim((string) parse_url($origin, PHP_URL_HOST), '.'));
        $install = strtolower(rtrim($installHost, '.'));
        if ($host === '' || $install === '') {
            return 'the address of the extension or of this install could not be read';
        }
        if ($host === $install || str_ends_with($host, '.' . $install)) {
            return 'its pages are on ' . $host . ', which a browser sends this install\'s sign-in cookies to. Its publisher must serve them'
                . ' from another domain';
        }

        return null;
    }

    /** The policy of the page that holds an extension's frame: that origin and nothing else is framed, and only this install frames it. */
    public static function policy(?string $origin): string
    {
        return "default-src 'none'; script-src 'self'; connect-src 'self'; style-src 'self'; base-uri 'none'; form-action 'none';"
            . ' frame-src ' . ($origin ?? "'none'") . "; frame-ancestors 'self'";
    }
}
