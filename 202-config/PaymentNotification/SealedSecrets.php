<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use Closure;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaVersion;
use Prosper202\Security\IntegrationSecretStore;
use Prosper202\Security\UnreadableSecret;

/**
 * Every live account's secrets of one provider from the sealed store
 * (IntegrationSecretStore): the current one, and the one it replaced while
 * its overlap lasts. One that cannot be opened is logged, left out and
 * noted, so a notification no other secret verifies is a failure the
 * provider sends again, and never "not verified".
 */
final class SealedSecrets
{
    private bool $unopened = false;

    /**
     * @param string $provider its name, for the log
     * @param Closure(string): list<string> $read the secrets a stored value lists, those that are none left out
     */
    public function __construct(
        private readonly string $name,
        private readonly string $provider,
        private readonly Closure $read,
    ) {
    }

    /**
     * Before the 1.9.80 upgrade nothing is read, and the notification fails
     * for the upgrade: its references have no table to be kept in yet.
     *
     * @return array<int, list<string>> account id => its secrets
     */
    public function all(Connection $conn, int $now): array
    {
        if (SchemaVersion::pendingUpgrade($conn->writeConnection(), PaymentReferences::SINCE, false) !== null) {
            throw new \RuntimeException($this->provider . '\'s notifications need the ' . PaymentReferences::SINCE
                . ' upgrade, which has not run');
        }
        $this->unopened = false;
        $secrets = [];
        foreach ((new IntegrationSecretStore($conn))->openEach($this->name, $now) as $accountId => $stored) {
            if ($stored instanceof UnreadableSecret) {
                $this->unopened = true;
                error_log($this->provider . ' notification: ' . $stored->getMessage());
                continue;
            }
            $keys = [];
            foreach ($stored->accepted() as $value) {
                array_push($keys, ...($this->read)($value));
            }
            if ($keys !== []) {
                $secrets[$accountId] = array_values(array_unique($keys));
            }
        }

        return $secrets;
    }

    /**
     * The accounts whose secret $matches, or null when none does.
     *
     * @param array<int, list<string>> $secrets as all()
     * @param Closure(string): bool $matches
     * @throws Refusal when it may be signed with a secret that could not be opened
     */
    public function verifiedBy(array $secrets, Closure $matches): ?Verification
    {
        $verified = [];
        foreach ($secrets as $accountId => $keys) {
            foreach ($keys as $index => $key) {
                if ($matches($key)) {
                    $verified[$accountId] = $index;
                    break;
                }
            }
        }
        if ($verified === [] && $this->unopened) {
            throw Refusal::of(
                OutcomeKind::FAILED,
                'The notification could not be verified just now: a stored ' . $this->provider . ' secret could not be'
                . ' opened (the server\'s error log names the account). Nothing was recorded; ' . $this->provider
                . ' sends it again.'
            );
        }

        return $verified === [] ? null : new Verification($verified);
    }
}
