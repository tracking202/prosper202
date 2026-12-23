<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;
use Prosper202\Security\IntegrationSecretStore;

/**
 * This install's signing keys: public halves in 202_referral_keys, the
 * newest one's secret half in the integration secrets store under account 0,
 * which no account has.
 */
final class ReferralKeys
{
    private const SECRET = 'referral_signing_key';
    private const INSTALL = 0;

    private readonly IntegrationSecretStore $secrets;

    public function __construct(private readonly Connection $conn, ?IntegrationSecretStore $secrets = null)
    {
        $this->secrets = $secrets ?? new IntegrationSecretStore($conn);
    }

    /** The install's referrer id; null before it has a key. */
    public function referrerId(): ?string
    {
        $stmt = $this->conn->prepareWrite('SELECT public_key FROM 202_referral_keys ORDER BY key_no LIMIT 1');
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : ReferralHash::referrerId((string) $row['public_key']);
    }

    /** Make the first key when there is none; the referrer id either way. */
    public function ensure(string $via, int $now): string
    {
        $id = $this->referrerId();
        if ($id !== null) {
            return $id;
        }
        $pair = sodium_crypto_sign_keypair();
        try {
            $this->conn->transaction(function () use ($pair, $via, $now): void {
                $this->store(1, $pair, null, $now, null, $via);
            });
        } catch (\Throwable $e) {
            // Two requests can both find none; the second takes the first's.
            if (!Connection::isMysqlError($e, 1062, 'Duplicate entry')) {
                throw $e;
            }
        }

        return $this->referrerId() ?? throw new \RuntimeException('The install\'s signing key was not stored');
    }

    /**
     * Sign with the current key.
     *
     * @return array{payloadType: string, payload: string, signatures: list<array{keyid: string, sig: string}>}
     */
    public function sign(string $type, string $payload, int $now): array
    {
        return Envelope::sign($type, $payload, $this->secretOf($this->newest(false), $now));
    }

    /**
     * Replace the signing key, the old one vouching for the new. $revokeOld
     * is for a key that leaked: everything it signed stops counting. The new
     * key's id.
     */
    public function rotate(bool $revokeOld, ?int $actorUserId, string $via, int $now): string
    {
        return $this->conn->transaction(function () use ($revokeOld, $actorUserId, $via, $now): string {
            $old = $this->newest(true);
            if ($old['key_no'] >= KeyDocument::MAX_KEYS) {
                throw new \RuntimeException('This install has used ' . KeyDocument::MAX_KEYS . ' signing keys, the most a key document lists');
            }
            $oldSecret = $this->secretOf($old, $now);
            $pair = sodium_crypto_sign_keypair();
            $public = sodium_crypto_sign_publickey($pair);
            $handover = Envelope::sign(Envelope::HANDOVER, KeyDocument::handoverPayload($public, $now), $oldSecret);
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_referral_keys (key_no, key_id, public_key, valid_from)'
                . ' SELECT key_no, key_id, public_key, valid_from FROM 202_referral_keys WHERE key_no = ?'
                . ' ON DUPLICATE KEY UPDATE valid_until = ?, revoked = ?'
            );
            // max(): a clock set back must not publish a key that stopped before it started.
            $this->conn->bind($stmt, 'iii', [$old['key_no'], max($now, $old['valid_from']), $revokeOld ? 1 : 0]);
            $this->conn->executeUpdate($stmt);
            $this->store($old['key_no'] + 1, $pair, $handover, $now, $actorUserId, $via);

            return ReferralHash::keyId($public);
        });
    }

    /**
     * The key document as published; null before there is a key.
     *
     * @return array<string, mixed>|null
     */
    public function document(?string $receiptEndpoint): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT key_id, public_key, valid_from, valid_until, revoked, handover FROM 202_referral_keys ORDER BY key_no'
        );
        $keys = [];
        $referrerId = null;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $referrerId ??= ReferralHash::referrerId((string) $row['public_key']);
            $keys[] = [
                'id' => (string) $row['key_id'],
                'alg' => 'Ed25519',
                'public' => base64_encode((string) $row['public_key']),
                'from' => (int) $row['valid_from'],
                'until' => $row['valid_until'] === null ? null : (int) $row['valid_until'],
                'revoked' => (int) $row['revoked'] === 1,
                'handover' => $row['handover'] === null
                    ? null : json_decode((string) $row['handover'], true, 8, JSON_THROW_ON_ERROR),
            ];
        }
        if ($referrerId === null) {
            return null;
        }

        return ['v' => 1, 'referrer' => $referrerId]
            + ($receiptEndpoint === null ? [] : ['receipt_endpoint' => $receiptEndpoint])
            + ['keys' => $keys];
    }

    /** @return array{key_no: int, key_id: string, valid_from: int} */
    private function newest(bool $lock): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT key_no, key_id, valid_from FROM 202_referral_keys ORDER BY key_no DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $row = $this->conn->fetchOne($stmt) ?? throw new \RuntimeException('This install has no signing key yet');

        return ['key_no' => (int) $row['key_no'], 'key_id' => (string) $row['key_id'], 'valid_from' => (int) $row['valid_from']];
    }

    /**
     * @param array{key_no: int, key_id: string, valid_from: int} $key
     * @return non-empty-string
     */
    private function secretOf(array $key, int $now): string
    {
        $secret = $this->secrets->open(self::INSTALL, self::SECRET, $now)?->current;
        $raw = $secret === null ? false : base64_decode($secret, true);
        if (
            $raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
            || ReferralHash::keyId(sodium_crypto_sign_publickey_from_secretkey($raw)) !== $key['key_id']
        ) {
            throw new \RuntimeException('The secret half of signing key ' . $key['key_id'] . ' is missing or is another key\'s');
        }

        return $raw;
    }

    /** @param array<string, mixed>|null $handover */
    private function store(
        int $keyNo,
        #[\SensitiveParameter] string $pair,
        ?array $handover,
        int $now,
        ?int $actorUserId,
        string $via
    ): void {
        $public = sodium_crypto_sign_publickey($pair);
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_referral_keys (key_no, key_id, public_key, valid_from, handover) VALUES (?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'issis', [
            $keyNo, ReferralHash::keyId($public), $public, $now,
            $handover === null ? null : json_encode($handover, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
        $this->conn->executeUpdate($stmt);
        $this->secrets->put(self::INSTALL, self::SECRET, base64_encode(sodium_crypto_sign_secretkey($pair)), 0, $actorUserId, $via, $now);
    }
}
