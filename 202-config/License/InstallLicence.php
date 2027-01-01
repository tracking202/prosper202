<?php

declare(strict_types=1);

namespace Prosper202\License;

use Prosper202\Database\Connection;
use Prosper202\License\Entitlement\Bundle;
use Prosper202\License\Entitlement\CurlLicencePortal;
use Prosper202\License\Entitlement\EntitlementStore;
use Prosper202\License\Entitlement\Identity;
use Prosper202\License\Entitlement\LicencePortal;
use Prosper202\License\Entitlement\LicenceState;
use Prosper202\License\Entitlement\MysqlEntitlementStore;
use Prosper202\License\Entitlement\Renewal;
use Prosper202\License\Entitlement\RootKeys;
use Prosper202\License\Entitlement\Taken;
use Prosper202\License\Entitlement\Taking;

/**
 * The signed licence this install holds: what it is worth, taking a new one
 * and renewing it. The licence gates (AUTH, the Go CLI's and the AI
 * connection's, PaidLicence) ask it first and fall back on the licence
 * service's answers as before; with no usable root key it answers
 * `unavailable` and reads nothing.
 *
 * Redirects, pixels, postbacks and recording never ask any of this
 * (ClickPathNeverReadsTheLicenceTest).
 */
final class InstallLicence
{
    /** How far the latest time seen may lag before a read moves it on. */
    private const int SEEN_EVERY = 86400;

    /** @var array<string, string> */
    private readonly array $roots;
    /** @var \Closure(): Identity */
    private readonly \Closure $identity;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param array<string, string>|null $roots kid => raw public key; null for the shipped ones
     * @param (\Closure(): Identity)|null $identity
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        private readonly \mysqli $db,
        private readonly EntitlementStore $store,
        ?array $roots = null,
        ?\Closure $identity = null,
        ?\Closure $clock = null,
    ) {
        $this->roots = $roots ?? RootKeys::usable();
        $this->identity = $identity ?? static fn (): Identity => Identity::of($db);
        $this->clock = $clock ?? time(...);
    }

    public static function of(\mysqli $db): self
    {
        return new self($db, new MysqlEntitlementStore(new Connection($db)));
    }

    /** What this request's install holds, for a caller without a connection of its own. */
    public static function stateOfThisInstall(): LicenceState
    {
        if (RootKeys::usable() === []) {
            return LicenceState::unavailable(time());
        }
        try {
            $db = function_exists('p202Mysqli') ? p202Mysqli() : ($GLOBALS['db'] ?? null);
        } catch (\Throwable $e) {
            error_log('p202: the held licence could not be read: ' . $e->getMessage());
            $db = null;
        }

        return $db instanceof \mysqli
            ? self::of($db)->state()
            : LicenceState::unreadable(time(), 'There is no database connection to read it over.');
    }

    /** Never throws: what cannot be read is `unreadable`, on which no gate decides. */
    public function state(): LicenceState
    {
        $clock = ($this->clock)();
        if ($this->roots === []) {
            return LicenceState::unavailable($clock);
        }
        try {
            $state = LicenceState::of($this->store->read(), $this->roots, ($this->identity)(), $clock);
        } catch (\Throwable $e) {
            // The files of a release are deployed before its upgrade makes the table.
            if (!Connection::isMysqlError($e, 1146, "doesn't exist")) {
                error_log('p202: the held licence could not be read: ' . $e->getMessage());
            }

            return LicenceState::unreadable($clock, $e instanceof \UnexpectedValueException
                ? $e->getMessage()
                : 'The database did not answer for it. The error log says why.');
        }
        if ($state->entitlement !== null && $clock - $state->held->lastSeen >= self::SEEN_EVERY) {
            try {
                $this->store->saw($clock);
            } catch (\Throwable $e) {
                error_log('p202: the latest time seen could not be kept for the licence: ' . $e->getMessage());
            }
        }

        return $state;
    }

    /** @throws \Throwable when it could not be stored; a refusal is an answer, not a throw */
    public function take(Bundle $offer): Taken
    {
        // Read before the row is locked: an install's id may have to be minted.
        $identity = ($this->identity)();
        $clock = ($this->clock)();

        return $this->store->change(
            fn ($held): Taken => Taking::of($held, $offer, $this->roots, $identity, $clock)
        );
    }

    public function renewal(?LicencePortal $portal = null): Renewal
    {
        if (!defined('PROSPER202_VERSION')) {
            require_once dirname(__DIR__) . '/version.php';
        }

        return new Renewal(
            $this->store,
            $portal ?? new CurlLicencePortal(),
            $this->state(...),
            fn (): string => PaidLicence::installKey($this->db),
            $this->take(...),
            (string) constant('PROSPER202_VERSION'),
            $this->clock
        );
    }

    public function usable(): bool
    {
        return $this->roots !== [];
    }

    /** Have the next cron run ask for the licence: the ClickServer API key was saved. Never throws. */
    public static function askSoon(): void
    {
        if (RootKeys::usable() === []) {
            return;
        }
        try {
            $db = function_exists('p202Mysqli') ? p202Mysqli() : ($GLOBALS['db'] ?? null);
            if ($db instanceof \mysqli) {
                (new MysqlEntitlementStore(new Connection($db)))->askSoon();
            }
        } catch (\Throwable $e) {
            error_log('p202: the licence renewal could not be brought forward: ' . $e->getMessage());
        }
    }
}
