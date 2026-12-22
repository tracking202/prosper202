<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Auth;
use Api\V3\Controllers\CapabilitiesController;
use Api\V3\Exception\UpstreamUnavailableException;
use Prosper202\Database\Connection;
use Prosper202\User\ApiKeyStore;

/**
 * POST /connect/licence-proof: this install confirming, for one of its AI
 * connections, that it holds its ClickServer API key. The key never leaves
 * the install: the answer is an HMAC-SHA256 under it of one challenge from
 * Tracking202, together with this install's own address, the connection's
 * user and access, and the connection's id. my.tracking202.com builds the
 * same string and compares.
 */
final class LicenceProof
{
    /** First in every signed string, so no other HMAC under the key can stand in for this one. */
    public const PURPOSE = 'p202-maxx-licence-proof-v1';

    /** The longest install address the MCP server accepts. */
    private const INSTALL_MAX = 255;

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
     * Returns [status, body]. $self is this install as the request reached
     * it. The caller has authenticated $bearer as $auth, a key and not a
     * session, and refused unknown fields.
     *
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function answer(\mysqli $db, Auth $auth, string $bearer, string $self, array $payload): array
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
            !is_string($install) || strlen($install) > self::INSTALL_MAX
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

        if (!self::isConnection($db, $bearer)) {
            return $refuse(403, 'forbidden', 'not_a_connection', 'Only an AI app\'s connection asks for this, with its own key.');
        }
        // Maxx is Setup's, as on /maxx.
        if (!$auth->hasPermission($db, 'access_to_setup_section')) {
            return $refuse(403, 'forbidden', 'no_setup', 'This connection\'s user has no access to Setup.');
        }
        if (self::accessOf($auth) !== $access) {
            return $refuse(403, 'forbidden', 'other_access', 'This connection was not approved with that access.');
        }
        if (!AiConnect::sameInstall($install, $self)) {
            return $refuse(403, 'forbidden', 'other_install', 'That is not the address of this install.');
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

    private static function isConnection(\mysqli $db, string $bearer): bool
    {
        if (!Auth::apiKeyLabelColumnExists($db)) {
            return false;
        }
        [$match, $types, $values] = ApiKeyStore::matchKey($db, $bearer);
        $conn = new Connection($db);
        $stmt = $conn->prepareRead('SELECT label FROM 202_api_keys WHERE ' . $match . ' LIMIT 1');
        $conn->bind($stmt, $types, $values);
        $row = $conn->fetchOne($stmt);

        return AiConnect::isConnectionLabel($row === null ? null : $row['label']);
    }
}
