<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Auth;
use Api\V3\Controllers\CapabilitiesController;
use Api\V3\Exception\UpstreamUnavailableException;
use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Click\TrackingDomain;
use Prosper202\Database\Connection;
use Prosper202\User\ApiKeyStore;

/**
 * POST /connect/licence-proof: this install confirming, for one of its AI
 * connections, that it holds its ClickServer API key. The key never leaves
 * the install: the answer is an HMAC-SHA256 under it of one challenge from
 * Tracking202, together with this install's address, the connection's
 * user and access, and the connection's id. my.tracking202.com builds the
 * same string and compares.
 *
 * The address is one the asker cannot choose (CLAUDE.md #16): where the
 * connection was approved, kept with its key, or for a connection approved
 * before 1.9.81 the owner's tracking domain. The request's Host decides
 * nothing.
 */
final class LicenceProof
{
    /** First in every signed string, so no other HMAC under the key can stand in for this one. */
    public const PURPOSE = 'p202-maxx-licence-proof-v1';

    private const HEX64 = '/^[0-9a-f]{64}$/D';

    public const FIELDS = ['challenge', 'install', 'access', 'connection', 'expires_at', 'licence_key_sha256'];

    /**
     * The proof for these fields. Each is preceded by its length in bytes, so
     * no two sets of fields give the same string (CLAUDE.md #17). The key is
     * folded as AiConnect::licenceKeyHash() folds it.
     */
    public static function sign(
        string $licenceKey,
        string $challenge,
        string $install,
        int $userId,
        string $access,
        string $connection,
        int $expiresAt
    ): string {
        $signed = '';
        foreach ([self::PURPOSE, $challenge, $install, (string) $userId, $access, $connection, (string) $expiresAt] as $field) {
            $signed .= strlen($field) . ':' . $field . "\n";
        }

        return hash_hmac('sha256', $signed, strtolower(trim($licenceKey)));
    }

    /**
     * Returns [status, body]. $server gives the install's path (its Host is
     * not read). The caller has authenticated $bearer as $auth, a key and not a
     * session, and refused unknown fields.
     *
     * @param array<string, mixed> $server normally $_SERVER
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function answer(\mysqli $db, Auth $auth, string $bearer, array $server, array $payload): array
    {
        $refuse = static fn (int $status, string $code, string $reason, string $message): array
            => [$status, ['error' => true, 'code' => $code, 'message' => $message, 'details' => ['reason' => $reason]]];

        foreach (['challenge', 'connection', 'licence_key_sha256'] as $field) {
            $value = $payload[$field] ?? null;
            if (!is_string($value) || preg_match(self::HEX64, $value) !== 1) {
                return $refuse(400, 'invalid_request', $field, $field . ' must be 64 lower-case hex digits.');
            }
        }
        $install = $payload['install'] ?? null;
        if (
            !is_string($install) || strlen($install) > AiConnect::INSTALL_MAX
            || preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?/([A-Za-z0-9._~-]+/)*$#D', $install) !== 1
        ) {
            return $refuse(400, 'invalid_request', 'install', 'install must be this install\'s address, ending in /.');
        }
        $access = $payload['access'] ?? null;
        if (!is_string($access) || !in_array($access, AiConnect::ACCESSES, true)) {
            return $refuse(400, 'invalid_request', 'access', 'access must be one of: ' . implode(', ', AiConnect::ACCESSES) . '.');
        }
        $expiresAt = $payload['expires_at'] ?? null;
        if (!is_int($expiresAt) || $expiresAt < 1) {
            return $refuse(400, 'invalid_request', 'expires_at', 'expires_at must be a Unix time in whole seconds.');
        }

        $key = self::keyRow($db, $bearer);
        if (!AiConnect::isConnectionLabel($key['label'])) {
            return $refuse(403, 'forbidden', 'not_a_connection', 'Only an AI app\'s connection asks for this, with its own key.');
        }
        // Maxx is Setup's, as on /maxx.
        if (!$auth->hasPermission($db, 'access_to_setup_section')) {
            return $refuse(403, 'forbidden', 'no_setup', 'This connection\'s user has no access to Setup.');
        }
        if (self::accessOf($auth) !== $access) {
            return $refuse(403, 'forbidden', 'other_access', 'This connection was not approved with that access.');
        }
        if ($key['connect_install'] !== null) {
            if (!AiConnect::sameInstall($install, $key['connect_install'])) {
                return $refuse(403, 'forbidden', 'other_install', 'This connection was approved at another address. '
                    . 'If this install is now at the address asked about, connect the AI app again there.');
            }
        } else {
            $domain = self::ownerTrackingDomain($db);
            if (
                TrackingDomain::normalize($domain) === ''
                || !AiConnect::sameInstall($install, TrackingBaseUrl::build($domain, $server, dirname(__DIR__, 3)))
            ) {
                return $refuse(403, 'forbidden', 'no_address', 'This connection was approved before the install kept '
                    . 'the address it was approved at, and the address asked about is not the install\'s tracking domain. '
                    . 'Connect the AI app again.');
            }
        }

        $licenceKey = CapabilitiesController::licenceKeyFor($db, $auth->userId());
        if ($licenceKey === null) {
            throw new UpstreamUnavailableException(
                'This install could not read its ClickServer API key just now; try again.',
                UpstreamUnavailableException::RETRY_AFTER,
                ['reason' => 'key_unreadable']
            );
        }
        if (trim($licenceKey) === '') {
            return $refuse(409, 'conflict', 'no_key', 'No ClickServer API key is saved on this install. Save it in Personal settings.');
        }
        if (!hash_equals(AiConnect::licenceKeyHash($licenceKey), $payload['licence_key_sha256'])) {
            return $refuse(409, 'conflict', 'key_changed', 'The ClickServer API key saved here changed after this connection '
                . 'was approved. Connect the AI app again.');
        }

        return [200, ['data' => [
            'user_id' => $auth->userId(),
            'proof' => self::sign(
                $licenceKey,
                $payload['challenge'],
                $install,
                $auth->userId(),
                $access,
                $payload['connection'],
                $expiresAt
            ),
        ]]];
    }

    /**
     * What the key may do in Setup, as an access. Read from the landing pages
     * area, which every release's connections hold; connections approved
     * before 1.9.81 have no maxx area.
     */
    private static function accessOf(Auth $auth): ?string
    {
        foreach (['write' => 'write', 'propose' => 'stage', 'read' => 'read'] as $access => $verb) {
            if ($auth->hasScope('landing-pages:' . $verb)) {
                return $access;
            }
        }

        return null;
    }

    /**
     * What the asking key was stored with: null where it has none, or where
     * the upgrade has yet to add the column.
     *
     * @return array{label: ?string, connect_install: ?string}
     */
    private static function keyRow(\mysqli $db, string $bearer): array
    {
        if (!Auth::apiKeyLabelColumnExists($db)) {
            return ['label' => null, 'connect_install' => null];
        }
        $install = Auth::apiKeyConnectInstallColumnExists($db) ? ', connect_install' : '';
        [$match, $types, $values] = ApiKeyStore::matchKey($db, $bearer);
        $conn = new Connection($db);
        $stmt = $conn->prepareRead('SELECT label' . $install . ' FROM 202_api_keys WHERE ' . $match . ' LIMIT 1');
        $conn->bind($stmt, $types, $values);
        $row = $conn->fetchOne($stmt);

        return ['label' => $row['label'] ?? null, 'connect_install' => $row['connect_install'] ?? null];
    }

    /** User 1's, as p202TrackingBaseUrl() reads it: any other user sets their own. */
    private static function ownerTrackingDomain(\mysqli $db): string
    {
        $conn = new Connection($db);
        $row = $conn->fetchOne($conn->prepareRead('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = 1 LIMIT 1'));

        return (string) ($row['user_tracking_domain'] ?? '');
    }
}
