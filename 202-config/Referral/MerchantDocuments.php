<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;

/**
 * Receipts and arrival acknowledgements merchants send, filed against the
 * click their token names. Filing one records no conversion and changes no
 * payout.
 */
final class MerchantDocuments
{
    public const MAX_BYTES = 65536;
    public const FILED = 201;
    public const ALREADY = 200;
    /** A merchant's clock may run this far from ours. */
    private const SKEW = 600;

    public function __construct(private readonly Connection $conn, private readonly MerchantKeys $merchants)
    {
    }

    /**
     * The HTTP status and the sentence for the merchant. Our token and record
     * come before the merchant's domain is asked anything, so only somebody
     * holding a token of ours can make this server fetch.
     *
     * @return array{status: int, message: string, field?: string}
     */
    public function file(string $body, ReferralKeys $keys, int $now): array
    {
        $envelope = json_decode($body, true, 8);
        $claims = Envelope::claims($envelope);
        if ($claims === null) {
            return ['status' => 400, 'message' => 'The body is not a signed document (a DSSE envelope with one signature)'];
        }
        $payload = (string) base64_decode((string) $envelope['payload'], true);
        try {
            $said = MerchantStatement::parse($claims['type'], $payload);
        } catch (InvalidDocument $e) {
            return ['status' => 400, 'message' => $e->getMessage(), 'field' => $e->field];
        }
        if ($said->at > $now + self::SKEW) {
            return ['status' => 400, 'message' => 'The document is dated in the future'];
        }
        $click = $said->token->referrerId === $keys->referrerId() ? $this->clickOf($said->token) : null;
        if ($click === null) {
            return ['status' => 404, 'message' => 'The token is not one this referrer issued, or its click has been deleted'];
        }
        if ($said->at < $click['at'] - self::SKEW) {
            return ['status' => 400, 'message' => 'The document is dated before its click'];
        }
        $kind = $said->type === Envelope::RECEIPT ? 'receipt' : 'ack';
        $subject = $said->orderHash ?? hash('sha256', $said->token->text());
        $hash = hash('sha256', Envelope::signingInput($claims['type'], $payload), true);

        $before = $this->filed($kind, $said->merchant, $subject);
        if ($before !== null && hash_equals($before, $hash)) {
            return ['status' => self::ALREADY, 'message' => 'Already filed'];
        }
        try {
            $merchant = $this->merchants->of($said->merchant, $claims['key_id'], $now);
        } catch (KeysUnavailable $e) {
            error_log('Prosper202 referral: a ' . $kind . ' waits for its merchant\'s keys: ' . $e->getMessage());

            return ['status' => 503, 'message' => 'The keys of ' . $said->merchant . ' could not be read from '
                . MerchantDomain::keysUrl($said->merchant) . '; send the document again later'];
        }
        if (($merchant->merchant !== null && $merchant->merchant !== $said->merchant)
            || $merchant->open($envelope, $claims['type']) === null) {
            return ['status' => 403, 'message' => 'The document is not signed by a key ' . $said->merchant . ' publishes'];
        }
        // Said only to the merchant that signed: another's order is not anyone else's to learn of.
        $conflict = ['status' => 409, 'message' => $kind === 'receipt'
            ? 'Another receipt for this order is already filed' : 'Another acknowledgement of this token is already filed'];
        if ($before !== null) {
            return $conflict;
        }
        try {
            $this->store($click['user_id'], $said, $kind, $subject, $hash, $envelope, $now);
        } catch (\Throwable $e) {
            if (!Connection::isMysqlError($e, 1062, 'Duplicate entry')) {
                throw $e;
            }

            return hash_equals((string) $this->filed($kind, $said->merchant, $subject), $hash)
                ? ['status' => self::ALREADY, 'message' => 'Already filed'] : $conflict;
        }

        return ['status' => self::FILED, 'message' => 'Filed'];
    }

    /** @return list<array<string, mixed>> newest first */
    public function list(int $userId, ?int $clickId, ?string $kind, int $limit): array
    {
        $where = 'user_id = ?';
        $values = [$userId];
        $types = 'i';
        if ($clickId !== null) {
            $where .= ' AND click_id = ?';
            $values[] = $clickId;
            $types .= 'i';
        }
        if ($kind !== null) {
            $where .= ' AND kind = ?';
            $values[] = $kind;
            $types .= 's';
        }
        $stmt = $this->conn->prepareRead(
            'SELECT document_id, click_id, kind, merchant, amount, currency, rule, occurred_at, received_at, envelope'
            . ' FROM 202_referral_documents WHERE ' . $where . ' ORDER BY document_id DESC LIMIT ?'
        );
        $this->conn->bind($stmt, $types . 'i', [...$values, $limit]);

        return array_map(static fn (array $row): array => [
            'document_id' => (int) $row['document_id'], 'click_id' => (int) $row['click_id'], 'kind' => (string) $row['kind'],
            'merchant' => (string) $row['merchant'], 'amount' => $row['amount'] === null ? null : (float) $row['amount'],
            'currency' => $row['currency'], 'rule' => $row['rule'], 'occurred_at' => (int) $row['occurred_at'],
            'received_at' => (int) $row['received_at'], 'document' => json_decode((string) $row['envelope'], true, 8, JSON_THROW_ON_ERROR),
        ], $this->conn->fetchAll($stmt));
    }

    /** @return array{user_id: int, at: int}|null */
    private function clickOf(ReferralToken $token): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT user_id, record, commitment FROM 202_ledger_records WHERE click_id = ? AND conv_id = 0');
        $this->conn->bind($stmt, 'i', [$token->clickId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null || !$token->matches((string) $row['commitment'])) {
            return null;
        }
        $record = json_decode((string) $row['record'], true, 4, JSON_THROW_ON_ERROR);

        return ['user_id' => (int) $row['user_id'], 'at' => (int) $record['at']];
    }

    private function filed(string $kind, string $merchant, string $subject): ?string
    {
        $stmt = $this->conn->prepareWrite('SELECT body_hash FROM 202_referral_documents WHERE kind = ? AND merchant = ? AND subject = ?');
        $this->conn->bind($stmt, 'sss', [$kind, $merchant, $subject]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : (string) $row['body_hash'];
    }

    /** @param array<string, mixed> $envelope */
    private function store(int $userId, MerchantStatement $said, string $kind, string $subject, string $hash, array $envelope, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_referral_documents (user_id, click_id, kind, merchant, subject, body_hash, amount, currency, rule,'
            . ' occurred_at, envelope, received_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'iisssssssisi', [
            $userId, $said->token->clickId, $kind, $said->merchant, $subject, $hash, $said->amount, $said->currency, $said->rule,
            $said->at, json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $now,
        ]);
        $this->conn->executeUpdate($stmt);
    }
}
