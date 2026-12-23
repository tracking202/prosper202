<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Apps\PublicIntake;
use Api\V3\Bootstrap;
use Api\V3\ErrorCode;
use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Database\Connection;
use Prosper202\Referral\InvalidDocument;
use Prosper202\Referral\KeysUnavailable;
use Prosper202\Referral\MerchantDocuments;
use Prosper202\Referral\MerchantDomain;
use Prosper202\Referral\MerchantKeys;
use Prosper202\Referral\ReferralKeys;
use Prosper202\Referral\ReferralSettings;
use Prosper202\Referral\Registry;

/**
 * What the referral protocol answers to anybody: this install's key document
 * (/.well-known/referral-keys/), the receipt endpoint
 * (tracking202/static/receipt.php) and the key registry
 * (/api/v3/referral/registry), when this install serves one.
 */
final class PublicReferral
{
    private const REGISTER_MAX_BYTES = 1024;

    private function __construct(private readonly Connection $conn)
    {
    }

    public static function keys(): never
    {
        PublicIntake::preflight(0, ['GET']);
        self::answer('referral-keys', 300, static function (self $own): array {
            $endpoint = $own->trackingBase() . 'tracking202/static/receipt.php';
            $document = (new ReferralKeys($own->conn))->document(str_starts_with($endpoint, 'https://') ? $endpoint : null);

            return $document === null
                ? ['status' => 404, 'body' => ['error' => true, 'message' => 'This install has no referral key yet', 'status' => 404]]
                : ['status' => 200, 'body' => $document, 'cache' => 'public, max-age=300'];
        });
    }

    public static function receipt(): never
    {
        PublicIntake::preflight(MerchantDocuments::MAX_BYTES, ['POST']);
        self::answer('referral-receipt', 120, static function (self $own): array {
            $body = PublicIntake::readBody(MerchantDocuments::MAX_BYTES);
            if (strlen($body) > MerchantDocuments::MAX_BYTES) {
                return self::problem(413, 'The document is over ' . MerchantDocuments::MAX_BYTES . ' bytes');
            }
            $keys = new ReferralKeys($own->conn);
            $filed = (new MerchantDocuments($own->conn, new MerchantKeys($own->conn)))->file($body, $keys, time());
            if ($filed['status'] < 400) {
                return ['status' => $filed['status'], 'body' => ['data' => ['message' => $filed['message']]]];
            }

            return self::problem($filed['status'], $filed['message'], isset($filed['field']) ? ['field' => $filed['field']] : []);
        });
    }

    /** GET /referral/registry/{referrer id}; POST /referral/registry {"domain": …}. */
    public static function registry(string $path): never
    {
        $id = trim(substr($path, strlen('/referral/registry')), '/');
        PublicIntake::preflight(self::REGISTER_MAX_BYTES, [$id === '' ? 'POST' : 'GET']);
        // Registering reads another server's keys, so it is allowed far less often.
        self::answer($id === '' ? 'referral-register' : 'referral-registry', $id === '' ? 10 : 300, static function (self $own) use ($id): array {
            if (!(new ReferralSettings($own->conn))->install()['registry_open']) {
                return self::problem(404, 'This install serves no key registry');
            }
            $registry = new Registry($own->conn);
            if ($id !== '') {
                if (preg_match('/\A[0-9a-f]{12}\z/D', $id) !== 1) {
                    return self::problem(400, 'A referrer id is 12 lower-case hex characters');
                }
                $entry = $registry->find($id);

                return $entry === null ? self::problem(404, 'No referrer ' . $id . ' is registered here')
                    : ['status' => 200, 'body' => ['data' => $entry], 'cache' => 'public, max-age=300'];
            }
            $body = json_decode(PublicIntake::readBody(self::REGISTER_MAX_BYTES), true, 4);
            if (!is_array($body) || array_keys($body) !== ['domain'] || !is_string($body['domain']) || !MerchantDomain::isOne($body['domain'])) {
                return self::problem(400, 'Send {"domain": "track.example"}: the lower-case domain your keys are published on');
            }
            try {
                return ['status' => 200, 'body' => ['data' => $registry->find($registry->register($body['domain'], time()))]];
            } catch (KeysUnavailable $e) {
                return self::problem(422, $e->getMessage());
            } catch (InvalidDocument $e) {
                return self::problem(409, $body['domain'] . ' ' . $e->getMessage());
            }
        });
    }

    /** The install's own address: the first account's tracking domain, as p202TrackingBaseForResponse() reads it. */
    private function trackingBase(): string
    {
        $row = $this->conn->fetchOne($this->conn->prepareWrite('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = 1'));

        return TrackingBaseUrl::buildForResponse((string) ($row['user_tracking_domain'] ?? ''), $_SERVER, dirname(__DIR__, 3));
    }

    /** @param \Closure(self): array{status: int, body: array<string, mixed>|null, cache?: string} $work */
    private static function answer(string $bucket, int $perMinute, \Closure $work): never
    {
        $db = PublicIntake::database();
        PublicIntake::rateLimit($bucket, $perMinute, 60);
        try {
            $result = $work(new self(new Connection($db)));
        } catch (\Throwable $e) {
            error_log('Prosper202 referral: ' . $bucket . ' failed: ' . $e->getMessage());
            $pending = Bootstrap::pendingUpgrade($db);
            if ($pending !== null) {
                Bootstrap::errorResponse($pending, 503, ['code' => ErrorCode::UPGRADE_PENDING]);
                exit;
            }
            $result = self::problem(500, 'Internal server error');
        }
        if ($result['status'] === 503) {
            header('Retry-After: 300');
        }
        Bootstrap::jsonResponse($result['body'] ?? [], $result['status'], $result['cache'] ?? 'no-store');
        exit;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function problem(int $status, string $message, array $extra = []): array
    {
        return ['status' => $status, 'body' => ['error' => true, 'message' => $message, 'status' => $status] + $extra];
    }
}
