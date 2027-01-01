<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\AuthException;
use Api\V3\Controllers\ConversionsController;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackCredential;
use Prosper202\Conversion\PostbackAuth\PostbackSignature;
use Prosper202\Database\Connection;
use Prosper202\Referral\ReferralIdentity;

/**
 * POST /conversions/signed: POST /conversions for a sender that holds no API
 * key. The body is the same; the request proves itself with the account's
 * postback signing secret, which can record conversions and do nothing else.
 *
 * X-P202-Signature = lower-case hex HMAC-SHA256, keyed with the signing
 * secret (its 64 characters as text), of
 *
 *     P202-CONVERSION-V1 \n <X-P202-Timestamp> \n <the body, byte for byte>
 *
 * The timestamp (Unix seconds) must be within WINDOW of this server's clock.
 * Sent again inside it, the same request is answered `duplicate`, as a retry
 * of POST /conversions is.
 *
 * The account is the owner of the click the body names, so the click is read
 * before the signature is checked: one that does not exist and one signed
 * with another secret get the same answer, which says nothing of the click.
 */
final class SignedConversion
{
    public const PATH = '/conversions/signed';
    public const VERSION = 'P202-CONVERSION-V1';
    public const TIMESTAMP = 'X-P202-Timestamp';
    public const SIGNATURE = 'X-P202-Signature';
    public const WINDOW = PostbackSignature::WINDOW;
    /** Requests a minute from one address. */
    public const PER_MINUTE = 600;

    private const REFUSED = 'The signature does not sign this body for the account of its click_id. Sign the exact'
        . ' bytes sent, with the postback signing secret of the account that owns the click (Setup > Postback/Pixel).';

    private function __construct()
    {
    }

    public static function sign(string $timestamp, string $body, #[\SensitiveParameter] string $secret): string
    {
        return hash_hmac('sha256', self::VERSION . "\n" . $timestamp . "\n" . $body, $secret);
    }

    /**
     * Check the request and record its conversion.
     *
     * @param array<array-key, mixed> $payload the body, decoded
     * @return array<string, mixed> the answer's body
     * @throws AuthException
     */
    public static function record(
        \mysqli $db,
        string $raw,
        array $payload,
        ?string $timestamp,
        ?string $signature,
        int $now
    ): array {
        $userId = self::account($db, $raw, $payload, $timestamp, $signature, $now);
        \Api\V3\RequestContext::setActorUserId($userId);
        $answer = (new ConversionsController($db, $userId))->create($payload, ConfirmedBy::SIGNATURE);
        // The secret records and does not read: what the sender stated, and the row's id.
        $row = $answer['data'];
        $answer['data'] = [
            'conv_id' => $row['conv_id'], 'click_id' => $row['click_id'], 'transaction_id' => $row['transaction_id'],
            'click_payout' => $row['click_payout'], 'currency' => $row['currency'], 'conv_time' => $row['conv_time'],
        ];

        return $answer;
    }

    /** @param array<array-key, mixed> $payload */
    private static function account(
        \mysqli $db,
        string $raw,
        array $payload,
        ?string $timestamp,
        ?string $signature,
        int $now
    ): int {
        if ($timestamp === null || $signature === null) {
            throw new AuthException('Send ' . self::TIMESTAMP . ' (Unix seconds) and ' . self::SIGNATURE
                . ' (the HMAC-SHA256 of the timestamp and the body, in hex). With an API key, use'
                . ' POST /conversions instead.', 401);
        }
        $at = PostbackSignature::timestamp($timestamp);
        if ($at === null || abs($now - $at) > self::WINDOW) {
            throw new AuthException(self::TIMESTAMP . ' must be Unix seconds within ' . self::WINDOW
                . ' seconds of this server\'s clock, which is at ' . $now . '. Sign and send the request again.', 401);
        }
        $clickId = ReferralIdentity::clickIdOf($payload['click_id'] ?? null) ?? $payload['click_id'] ?? null;
        $clickId = QueryInt::required(
            ['click_id' => $clickId],
            'click_id',
            1,
            PHP_INT_MAX,
            'the click the conversion is recorded on'
        );
        $conn = new Connection($db);
        $stmt = $conn->prepareWrite('SELECT c.user_id FROM ' . LatestVisit::of('?') . ' AS c LIMIT 1');
        $conn->bind($stmt, 'i', [$clickId]);
        $userId = (int) ($conn->fetchOne($stmt)['user_id'] ?? 0);
        $signed = false;
        if ($userId > 0 && preg_match('/\A[0-9a-fA-F]{64}\z/D', $signature) === 1) {
            $store = new PostbackAuthStore($conn);
            $settings = $store->settings(
                $store->credentialAccount($userId),
                [PostbackCredential::SIGNING_SECRET],
                $now
            );
            foreach ($settings->validSecrets($now) as $secret) {
                $signed = hash_equals(self::sign($timestamp, $raw, $secret), strtolower($signature)) || $signed;
            }
        }
        if (!$signed) {
            throw new AuthException(self::REFUSED, 401);
        }

        return $userId;
    }
}
