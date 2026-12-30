<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TimeBound;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Click\ClickRef;
use Prosper202\Click\TrackingDomain;
use Prosper202\Database\Connection;
use Prosper202\Referral\Claims;
use Prosper202\Referral\Envelope;
use Prosper202\Referral\EventLedger;
use Prosper202\Referral\InvalidDocument;
use Prosper202\Referral\KeysUnavailable;
use Prosper202\Referral\MerchantDocuments;
use Prosper202\Referral\MerchantDomain;
use Prosper202\Referral\MerchantKeys;
use Prosper202\Referral\ReferralKeys;
use Prosper202\Referral\ReferralSettings;
use Prosper202\Referral\ReferralToken;
use Prosper202\Referral\Registration;
use Prosper202\Referral\Registry;
use Prosper202\Referral\RemoteJson;

/**
 * Referral tokens, claims, receipts and the event ledger, under /referral.
 * The routes ask for access_to_campaign_data (a ledger record holds a
 * click's cost and payout), and for an admin where the whole install's keys,
 * ledger or registry is changed or checked.
 */
final class ReferralController
{
    use AccountTimezone;
    use StatementHelpers;

    private const ACCOUNT_KEYS = ['emit_token'];
    private const INSTALL_KEYS = ['ledger_enabled', 'witness_url', 'witness_public_key', 'registry_open', 'registry_url'];
    private const CLAIM_KEYS = ['merchant', 'time_from', 'time_to', 'campaign_ids', 'include_excluded'];
    private const MAX_CAMPAIGNS = 100;
    private const UPSTREAM = ['upstream' => 'registry'];

    private readonly Connection $conn;
    private readonly ReferralKeys $keys;
    private readonly ReferralSettings $settings;

    public function __construct(private readonly \mysqli $db, private readonly int $userId, private readonly RemoteJson $remote = new RemoteJson())
    {
        $this->conn = new Connection($db);
        $this->keys = new ReferralKeys($this->conn);
        $this->settings = new ReferralSettings($this->conn);
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        return ['data' => [
            'referrer_id' => $this->keys->referrerId(),
            'emit_token' => $this->settings->emitsToken($this->userId),
            'ledger_enabled' => (new EventLedger($this->conn, $this->keys))->status()['enabled'],
        ] + $this->settings->install()];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @param \Closure(): void $mayChangeLinks refuses a caller who may not change the account's links
     * @param \Closure(): void $mayChangeInstall refuses one who may not change what every account shares
     * @return array<string, mixed>
     */
    public function updateSettings(array $payload, \Closure $mayChangeLinks, \Closure $mayChangeInstall): array
    {
        PayloadKeys::refuseUnknown($payload, [...self::ACCOUNT_KEYS, ...self::INSTALL_KEYS], 'the referral settings');
        if (array_intersect_key($payload, array_flip(self::INSTALL_KEYS)) !== []) {
            $mayChangeInstall();
        }
        if (array_key_exists('emit_token', $payload)) {
            $mayChangeLinks();
        }
        if ($payload === []) {
            throw new ValidationException('Nothing to change', ['emit_token' => 'send at least one of ' . implode(', ', [...self::ACCOUNT_KEYS, ...self::INSTALL_KEYS])]);
        }
        $errors = [];
        foreach (['emit_token', 'ledger_enabled', 'registry_open'] as $flag) {
            if (array_key_exists($flag, $payload) && !is_bool($payload[$flag])) {
                $errors[$flag] = 'must be true or false';
            }
        }
        foreach (['witness_url', 'registry_url'] as $url) {
            if (($payload[$url] ?? null) !== null) {
                $why = !is_string($payload[$url]) || strlen($payload[$url]) > 500 ? 'must be an https URL of at most 500 characters, or null'
                    : (new WebhookGuard())->webhookRefusal($payload[$url], RemoteJson::PORTS);
                if ($why !== null) {
                    $errors[$url] = $why;
                }
            }
        }
        $key = $payload['witness_public_key'] ?? null;
        if ($key !== null && (!is_string($key) || strlen((string) base64_decode($key, true)) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)) {
            $errors['witness_public_key'] = 'must be the witness\'s 32-byte Ed25519 key in base64, or null';
        }
        $install = array_intersect_key($payload, array_flip(self::INSTALL_KEYS)) + $this->settings->install();
        if ($errors === [] && ($install['witness_url'] === null) !== ($install['witness_public_key'] === null)) {
            $missing = $install['witness_url'] === null ? 'witness_url' : 'witness_public_key';
            $errors[$missing] = 'is needed with the other: a witness\'s answer counts only when its own key signed it';
        }
        PayloadKeys::refuse($errors);

        $now = time();
        $this->conn->transaction(function () use ($payload, $install, $now): void {
            if (array_key_exists('ledger_enabled', $payload)) {
                (new EventLedger($this->conn, $this->keys))->setEnabled($payload['ledger_enabled'], $now);
            }
            if (array_intersect_key($payload, array_flip(self::INSTALL_KEYS)) !== []) {
                $this->settings->setInstall($install, $now);
            }
            if (array_key_exists('emit_token', $payload)) {
                $this->settings->setEmitsToken($this->userId, $payload['emit_token'], $now);
            }
        });
        if (($payload['emit_token'] ?? false) === true) {
            $this->keys->ensure('api', $now);
        }

        return $this->settings();
    }

    /** @return array<string, mixed> */
    public function key(): array
    {
        return ['data' => $this->keys->document(null) ?? throw new NotFoundException('This install has no referral key yet; the cron job makes it on its first run')];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function rotateKey(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['revoke'], 'a key rotation');
        $revoke = $payload['revoke'] ?? false;
        if (!is_bool($revoke)) {
            throw new ValidationException('Invalid key rotation', ['revoke' => 'must be true or false']);
        }
        $now = time();
        $this->keys->ensure('api', $now);

        return ['data' => ['key_id' => $this->keys->rotate($revoke, $this->userId, 'api', $now), 'revoked_previous' => $revoke]];
    }

    /** @return array<string, mixed> */
    public function ledger(): array
    {
        return ['data' => (new EventLedger($this->conn, $this->keys))->status()];
    }

    /** @return array<string, mixed> */
    public function verifyLedger(): array
    {
        return ['data' => (new EventLedger($this->conn, $this->keys))->verify()];
    }

    /**
     * What the ledger committed to about one click, with the nonce that opens
     * it, and every document about it, the strongest evidence first.
     *
     * @return array<string, mixed>
     */
    public function click(string $subid): array
    {
        $clickId = ClickRef::plain($subid) ?? throw new ValidationException('Invalid click', ['click' => 'must be a click id or a referral token of this install']);
        $stmt = $this->conn->prepareWrite(
            'SELECT nonce, record, commitment, sealed_seq FROM 202_ledger_records WHERE click_id = ? AND conv_id = 0 AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$clickId, $this->userId]);
        $row = $this->conn->fetchOne($stmt) ?? throw new NotFoundException('No ledger record of click ' . $clickId . ' in this account');
        $referrerId = $this->keys->referrerId();
        $documents = (new MerchantDocuments($this->conn, new MerchantKeys($this->conn)))->list($this->userId, $clickId, null, 100);
        $stmt = $this->conn->prepareRead(
            'SELECT conv_id, click_payout, currency, source, conv_time FROM 202_conversion_logs'
            . ' WHERE click_id = ? AND user_id = ? AND deleted = 0 ORDER BY conv_id LIMIT 100'
        );
        $this->conn->bind($stmt, 'ii', [$clickId, $this->userId]);

        return ['data' => [
            'click_id' => $clickId,
            'token' => $referrerId === null ? null : ReferralToken::issue($referrerId, $clickId, (string) $row['commitment']),
            'record' => (string) $row['record'],
            'nonce' => bin2hex((string) $row['nonce']),
            'commitment' => bin2hex((string) $row['commitment']),
            'ledger_entry' => $row['sealed_seq'] === null ? null : (int) $row['sealed_seq'],
            'receipts' => array_values(array_filter($documents, static fn (array $d): bool => $d['kind'] === 'receipt')),
            'conversions' => array_map(static fn (array $c): array => [
                'conv_id' => (int) $c['conv_id'], 'payout' => (float) $c['click_payout'], 'currency' => $c['currency'],
                'source' => $c['source'], 'conv_time' => (int) $c['conv_time'],
            ], $this->conn->fetchAll($stmt)),
            'acks' => array_values(array_filter($documents, static fn (array $d): bool => $d['kind'] === 'ack')),
        ]];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function claims(array $params): array
    {
        self::refuseUnknownParams($params, ['limit']);

        return ['data' => (new Claims($this->conn, $this->keys))->list($this->userId, QueryInt::param($params, 'limit', 50, 1, 500, 'claims, newest first'))];
    }

    /** @return array<string, mixed> */
    public function claim(int $id): array
    {
        return ['data' => (new Claims($this->conn, $this->keys))->get($this->userId, $id) ?? throw new NotFoundException('No claim ' . $id . ' in this account')];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function createClaim(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::CLAIM_KEYS, 'a claim');
        $now = time();
        $errors = [];
        $merchant = $payload['merchant'] ?? null;
        if (!is_string($merchant) || !MerchantDomain::isOne($merchant)) {
            $errors['merchant'] = 'must be the merchant\'s lower-case domain, such as shop.example';
        }
        [$from, $to] = TimeBound::window($payload, fn (): string => $this->accountTimezone());
        foreach (['time_from' => $from, 'time_to' => $to] as $end => $at) {
            if ($at === null) {
                $errors[$end] = 'is required: the period the clicks were sent in';
            }
        }
        if ($to !== null && $to > $now - Claims::SETTLE) {
            $errors['time_to'] = 'must be at least ' . intdiv(Claims::SETTLE, 60) . ' minutes ago: newer clicks may not be in the ledger yet';
        }
        $errors += PayloadKeys::valueListErrors($payload, 'campaign_ids', 'a campaign id', static fn (mixed $id): ?string
            => is_int($id) && $id > 0 ? null : 'must be a campaign id');
        $campaigns = $payload['campaign_ids'] ?? null;
        if (!isset($errors['campaign_ids']) && (!is_array($campaigns) || $campaigns === [] || count($campaigns) > self::MAX_CAMPAIGNS)) {
            $errors['campaign_ids'] = 'must list 1 to ' . self::MAX_CAMPAIGNS . ' campaigns whose clicks went to this merchant';
        }
        if (!is_bool($payload['include_excluded'] ?? false)) {
            $errors['include_excluded'] = 'must be true or false';
        }
        PayloadKeys::refuse($errors);
        $campaigns = array_values(array_unique($campaigns));
        $this->ownCampaigns($campaigns);
        $claims = new Claims($this->conn, $this->keys);
        try {
            $made = $claims->issue(
                $this->userId,
                $merchant,
                $from,
                $to,
                $campaigns,
                $payload['include_excluded'] ?? false,
                $now
            );
        } catch (InvalidDocument $e) {
            throw new ValidationException('The claim was not signed', [$e->field => $e->problem], $e);
        }

        return ['data' => $claims->get($this->userId, $made['claim_id']) + ['clicks_without_record' => $made['without_record']]];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function receipts(array $params): array
    {
        self::refuseUnknownParams($params, ['click_id', 'kind', 'limit']);
        $kind = $params['kind'] ?? null;
        if ($kind !== null && !in_array($kind, ['receipt', 'ack'], true)) {
            throw new ValidationException('Invalid kind', ['kind' => 'must be receipt or ack']);
        }
        $clickId = null;
        if (array_key_exists('click_id', $params)) {
            $clickId = ClickRef::plain($params['click_id'])
                ?? throw new ValidationException('Invalid click_id', ['click_id' => 'must be a click id or a referral token of this install']);
        }

        return ['data' => (new MerchantDocuments($this->conn, new MerchantKeys($this->conn)))
            ->list($this->userId, $clickId, $kind, QueryInt::param($params, 'limit', 50, 1, 500, 'documents, newest first'))];
    }

    /** @return array<string, mixed> */
    public function resolve(string $referrerId): array
    {
        if (preg_match('/\A[0-9a-f]{12}\z/D', $referrerId) !== 1) {
            throw new ValidationException('Invalid referrer id', ['referrer' => 'must be 12 lower-case hex characters']);
        }
        $url = $this->settings->install()['registry_url'];
        try {
            $found = (new Registry($this->conn, $this->remote))->resolve($referrerId, $url);
        } catch (KeysUnavailable $e) {
            throw new UpstreamUnavailableException($e->getMessage(), null, self::UPSTREAM, $e);
        }

        return ['data' => $found ?? throw new NotFoundException('No referrer ' . $referrerId . ' is registered'
            . ($url === null ? ' here, and no registry_url is set to ask' : ' here or at the registry'))];
    }

    /**
     * List this install's keys at the registry it is set to ask.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function register(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a registration');
        $url = $this->settings->install()['registry_url']
            ?? throw new ValidationException('No registry to register with', ['registry_url' => 'is not set; set it with PUT /referral/settings']);
        $row = $this->conn->fetchOne($this->conn->prepareWrite('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = 1'));
        $domain = strtolower(TrackingDomain::normalize((string) ($row['user_tracking_domain'] ?? '')));
        if (!MerchantDomain::isOne($domain)) {
            throw new ValidationException('No domain to register', ['domain' => 'the install\'s tracking domain (Account > Personal Settings of user 1) is '
                . ($domain === '' ? 'not set' : '"' . $domain . '", not a plain domain name') . '; a registry reads your keys from it']);
        }
        $now = time();
        $signed = $this->keys->sign(Envelope::REGISTRATION, Registration::payload($this->keys->ensure('api', $now), $domain, $now), $now);
        try {
            $answer = $this->remote->ask($url, json_encode($signed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } catch (KeysUnavailable $e) {
            throw new UpstreamUnavailableException($e->getMessage(), UpstreamUnavailableException::RETRY_AFTER, self::UPSTREAM, $e);
        }
        $entry = is_array($answer['body']) ? ($answer['body']['data'] ?? null) : null;
        if ($answer['status'] !== 200 || !is_array($entry) || ($entry['referrer'] ?? null) !== $this->keys->referrerId()) {
            $said = is_array($answer['body']) && is_string($answer['body']['message'] ?? null) ? ': ' . $answer['body']['message'] : '';
            throw new UpstreamUnavailableException('The registry did not list ' . $domain . ' (HTTP ' . $answer['status'] . ')' . mb_substr($said, 0, 300), null, self::UPSTREAM);
        }

        return ['data' => ['referrer' => $entry['referrer'], 'domain' => $domain, 'registry' => $url]];
    }

    /** @param non-empty-list<int> $ids */
    private function ownCampaigns(array $ids): void
    {
        $stmt = $this->conn->prepareRead(
            'SELECT aff_campaign_id FROM 202_aff_campaigns WHERE user_id = ? AND aff_campaign_id IN ('
            . implode(', ', array_fill(0, count($ids), '?')) . ')'
        );
        $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$this->userId, ...$ids]);
        $gone = array_diff($ids, array_map(static fn (array $row): int => (int) $row['aff_campaign_id'], $this->conn->fetchAll($stmt)));
        if ($gone !== []) {
            throw new ValidationException('Invalid campaign_ids', ['campaign_ids' => 'not campaigns of this account: ' . implode(', ', $gone)]);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $accepted
     */
    private static function refuseUnknownParams(array $params, array $accepted): void
    {
        $errors = [];
        foreach (array_diff(array_map(strval(...), array_keys($params)), $accepted) as $key) {
            $errors[$key] = 'is not a parameter here. Accepted: ' . implode(', ', $accepted);
        }
        if ($errors !== []) {
            throw new ValidationException('Unknown parameter', $errors);
        }
    }
}
