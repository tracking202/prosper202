<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Database\Connection;
use Prosper202\Identity\CustomerId;
use Prosper202\Identity\IdentityKeys;
use RuntimeException;

/**
 * Landing-page personalization tokens.
 *
 * Security model (mint-at-redirect, seal-at-first-use, replay-after):
 *  - Tokens are 256-bit CSPRNG values — bearer capabilities that name
 *    nothing; only sha256(token) is stored, so neither the DB nor logs can
 *    be used to forge a live cookie.
 *  - Minted ONLY for visitors who resolve to a known customer through an
 *    explicit signal (cust param alias, configured c-param alias, or a
 *    click already stamped with a customer). Never from IP guessing.
 *  - First redemption must happen within the first-use window; the response
 *    payload is then SEALED into `snapshot`. Every later redemption returns
 *    the snapshot verbatim until replay_until — reloads keep working, but a
 *    leaked token can never reveal anything the visitor didn't already see.
 *  - Payload fields come exclusively from the account's allowlist pref
 *    (202_users_pref.user_ltv_personalization_fields): CRM names from
 *    ALLOWED_CRM_FIELDS plus `cf:<field_key>` custom-field entries.
 *    Email/phone/address/revenue/refs are never eligible.
 */
final class MysqlPersonalizationRepository
{
    /** CRM columns eligible for the allowlist pref. Deliberately tiny. */
    public const ALLOWED_CRM_FIELDS = ['first_name', 'last_name', 'company', 'city', 'country'];

    /**
     * Payload-key prefix for custom-field ('cf:<key>') values. Keeps them in a
     * namespace disjoint from CRM fields, so cf:city and CRM city hold their
     * own payload keys and revoking one never leaves the other's sealed value
     * replaying. Landing-page elements opt in with name="t202p13n_cf_<key>".
     */
    public const CUSTOM_FIELD_PAYLOAD_PREFIX = 'cf_';

    /** Seconds a fresh token may be redeemed for live data. */
    public const FIRST_USE_WINDOW = 3600; // 60 minutes

    /** Seconds a sealed snapshot keeps replaying (UX: reloads never break). */
    public const REPLAY_WINDOW = 2592000; // 30 days

    private ?IdentityKeys $identityKeys = null;

    public function __construct(private Connection $conn)
    {
    }

    /**
     * The account's personalization allowlist, parsed from the pref.
     * Empty array = feature disabled.
     *
     * @return list<string> entries like 'first_name' or 'cf:loyalty_tier'
     */
    public function allowedFields(int $userId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT user_ltv_personalization_fields FROM 202_users_pref WHERE user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);
        $raw = trim((string) ($row['user_ltv_personalization_fields'] ?? ''));
        if ($raw === '') {
            return [];
        }

        $fields = [];
        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (self::isAllowedEntry($entry)) {
                $fields[] = $entry;
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * The single source of truth for the allowlist grammar, shared by this
     * parser and the settings UI's save-time validation so the two can never
     * drift. cf: keys use the exact charset MysqlCustomerFieldRepository
     * enforces at field creation, so nothing valid is excluded.
     */
    public static function isAllowedEntry(string $entry): bool
    {
        return in_array($entry, self::ALLOWED_CRM_FIELDS, true)
            || $entry === 'rec:next_offer'
            || preg_match('/^cf:[a-z0-9_]{1,64}$/', $entry) === 1;
    }

    /**
     * Resolve the visiting customer at redirect time, READ-ONLY (minting must
     * never create identity — that is ingest's job):
     *  1. explicit ref from the tracking URL (cust/customer_ref) -> alias lookup
     *  2. account's configured c-param value from the URL -> alias lookup
     *  3. a click id from the request cookies -> 202_clicks_tracking stamp
     * Returns null when no explicit signal resolves. IP-based guessing is
     * deliberately not an option here (wrong-person PII risk).
     *
     * A ref from the URL (1 and 2) resolves only when cust_sig is the
     * account's signature of it (CustomerId: "<type>:<ref>", the type the
     * lookup uses; a c-param value signs as custom). The URL is the
     * visitor's to write, and a resolved customer gets a token that unlocks
     * their CRM fields, so an unsigned or wrongly signed ref resolves nobody
     * and is not looked up.
     *
     * @param array<string, mixed> $get Typically $_GET.
     * @param int $cookieClickId Click id from the request's subid cookie (0 = none).
     * @param bool $allowClickFallback When false, only the explicit URL
     *        signals (cust/c-param) resolve — used to avoid re-minting on
     *        every pageview when the page already holds a token.
     */
    public function resolveVisitorCustomer(int $userId, array $get, int $cookieClickId, bool $allowClickFallback = true): ?int
    {
        $ref = '';
        foreach (['cust', 'customer_ref'] as $key) {
            if (isset($get[$key]) && is_scalar($get[$key]) && trim((string) $get[$key]) !== '') {
                $ref = trim((string) $get[$key]);
                break;
            }
        }
        if ($ref !== '') {
            // The lookup must be typed exactly like ingest's alias creation
            // (default 'custom'): the same value can exist under different
            // alias types for DIFFERENT customers, and an untyped match
            // could seal another customer's CRM fields into the token.
            $type = $this->aliasTypeFromRequest($get);
            if ($type !== null && $this->refIsSigned($userId, $type, $ref, $get)) {
                $found = $this->lookupAlias($userId, $type, $ref);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        $cparam = $this->customerCParamPref($userId);
        if ($cparam >= 1 && $cparam <= 4) {
            $key = 'c' . $cparam;
            $value = isset($get[$key]) && is_scalar($get[$key]) ? trim((string) $get[$key]) : '';
            if ($value !== '' && $this->refIsSigned($userId, 'custom', $value, $get)) {
                // Ingest registers c-param fallback refs as 'custom' aliases.
                $found = $this->lookupAlias($userId, 'custom', $value);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        if ($allowClickFallback && $cookieClickId > 0) {
            $stmt = $this->conn->prepareRead(
                'SELECT ct.customer_id FROM 202_clicks_tracking ct
                 JOIN 202_customers c ON c.customer_id = ct.customer_id AND c.user_id = ?
                 WHERE ct.click_id = ? LIMIT 1'
            );
            $this->conn->bind($stmt, 'ii', [$userId, $cookieClickId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row !== null && (int) $row['customer_id'] > 0) {
                return (int) $row['customer_id'];
            }
        }

        return null;
    }

    /**
     * Mint a token for a resolved customer. Returns the raw token for the
     * cookie; only its hash is stored.
     */
    public function mint(int $userId, int $customerId, int $clickId, int $now): string
    {
        $rawToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $tokenHash = hash('sha256', $rawToken, true);

        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_personalization_tokens
                (token_hash, user_id, customer_id, click_id, created_at, first_use_deadline, replay_until, redeemed_at, snapshot)
             VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NULL)'
        );
        $this->conn->bind($stmt, 'siiiiii', [
            $tokenHash,
            $userId,
            $customerId,
            $clickId > 0 ? $clickId : null,
            $now,
            $now + self::FIRST_USE_WINDOW,
            $now + self::REPLAY_WINDOW,
        ]);
        $this->conn->execute($stmt);
        $stmt->close();

        return $rawToken;
    }

    /**
     * Redeem a token. Returns the personalization payload, or [] for
     * unknown/expired/disabled — indistinguishable to the caller (no oracle).
     *
     *  - First redemption (within first_use_deadline): builds the payload
     *    from the account allowlist, atomically seals it as the snapshot.
     *  - Later redemptions (until replay_until): the sealed snapshot,
     *    verbatim — never fresh data.
     *
     * @return array<string, string>
     */
    public function redeem(string $rawToken, int $now, string $origin = ''): array
    {
        $rawToken = trim($rawToken);
        // 32 random bytes base64url-encode to 43 chars; reject anything else
        // before touching the database.
        if (strlen($rawToken) < 40 || strlen($rawToken) > 64 || preg_match('/^[A-Za-z0-9_\-]+$/', $rawToken) !== 1) {
            return [];
        }
        $tokenHash = hash('sha256', $rawToken, true);

        $stmt = $this->conn->prepareWrite(
            'SELECT p13n_id, user_id, customer_id, first_use_deadline, replay_until, redeemed_at, snapshot, click_id
             FROM 202_personalization_tokens WHERE token_hash = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 's', [$tokenHash]);
        $token = $this->conn->fetchOne($stmt);
        if ($token === null || $now > (int) $token['replay_until']) {
            return [];
        }

        $landing = ['click' => (int) ($token['click_id'] ?? 0), 'origin' => $origin];

        // Sealed: replay the snapshot. This is the UX guarantee — reloads
        // and repeat pageviews keep personalizing — and the privacy
        // guarantee: nothing new can ever come out of this token. The
        // operator's CURRENT allowlist still gates the frozen data, though:
        // clearing the pref (personalization off) or removing a field must
        // revoke already-sealed PII immediately, not after the 30-day replay
        // window drains.
        if ($token['redeemed_at'] !== null) {
            $snapshot = json_decode((string) ($token['snapshot'] ?? ''), true);
            if (!is_array($snapshot) || $snapshot === []) {
                return [];
            }
            $fields = $this->allowedFields((int) $token['user_id']);
            if ($fields === []) {
                return [];
            }

            return $this->replay($snapshot, $token, $fields, $landing, $now);
        }

        if ($now > (int) $token['first_use_deadline']) {
            return [];
        }

        return (new MysqlRecommendationRepository($this->conn))->deliver(
            (int) $token['user_id'],
            (int) $token['customer_id'],
            fn (): array => $this->seal($token, $landing, $now)
        );
    }

    /** The snapshot and its delivery commit together while the customer is locked. */
    private function seal(array $token, array $landing, int $now): array
    {
        $impression = null;
        $payload = $this->buildPayload((int) $token['user_id'], (int) $token['customer_id'], $landing, $now, $impression);
        $snapshot = $payload;
        if (isset($impression['pool'])) {
            // Private seal metadata never appears in a browser response.
            $snapshot['_offer'] = [$impression['pool'], $impression['campaign_id'], $now];
        }
        $encoded = json_encode($snapshot);
        if ($encoded === false) {
            error_log('p13n: failed to encode personalization payload for token ' . (int) $token['p13n_id']);
            return [];
        }

        // Atomic seal: exactly one request wins the race; everyone else
        // (including this request, if it lost) replays the stored snapshot.
        $seal = $this->conn->prepareWrite(
            'UPDATE 202_personalization_tokens SET redeemed_at = ?, snapshot = ?
             WHERE p13n_id = ? AND redeemed_at IS NULL'
        );
        $this->conn->bind($seal, 'isi', [$now, $encoded, (int) $token['p13n_id']]);
        $sealed = $this->conn->executeUpdate($seal);

        if ($sealed === 0) {
            // Lost a concurrent race — return the winner's snapshot so both
            // requests render identical content.
            $again = $this->conn->prepareWrite(
                'SELECT snapshot FROM 202_personalization_tokens WHERE p13n_id = ? LIMIT 1'
            );
            $this->conn->bind($again, 'i', [(int) $token['p13n_id']]);
            $row = $this->conn->fetchOne($again);
            $snapshot = json_decode((string) ($row['snapshot'] ?? ''), true);
            return is_array($snapshot)
                ? $this->replay($snapshot, $token, $this->allowedFields((int) $token['user_id']), $landing, $now)
                : [];
        }

        // Impression bookkeeping ONLY for the request that won the seal: a
        // concurrent loser renders the same snapshot but is the same visit,
        // and counting it twice would advance fatigue/scoring stats early.
        // An exposure write failure must roll back a pooled seal. The endpoint
        // already answers an empty payload when the transaction cannot commit.
        if ($impression !== null) {
            try {
                (new MysqlRecommendationRepository($this->conn))->recordImpression(
                    (int) $token['user_id'],
                    (int) $token['customer_id'],
                    (int) $impression['campaign_id'],
                    'lp',
                    (string) $impression['basis'],
                    $now,
                    $impression['pool'] ?? null
                );
            } catch (\Throwable $e) {
                if (isset($impression['pool'])) {
                    throw $e;
                }
                error_log('LTV recommendation impression log failed: ' . $e->getMessage());
            }
        }

        return $payload;
    }

    /**
     * Resolve a raw token to its customer, for WRITE-side use (site event
     * instrumentation). Unlike redeem(), sealing does not matter here —
     * recording an event is not a data read, so any token still inside its
     * replay window proves "this browser belongs to customer X".
     *
     * @return array{userId: int, customerId: int, clickId: int|null}|null
     */
    public function customerForToken(string $rawToken, int $now): ?array
    {
        $rawToken = trim($rawToken);
        if (strlen($rawToken) < 40 || strlen($rawToken) > 64 || preg_match('/^[A-Za-z0-9_\-]+$/', $rawToken) !== 1) {
            return null;
        }
        $tokenHash = hash('sha256', $rawToken, true);

        $stmt = $this->conn->prepareRead(
            'SELECT user_id, customer_id, click_id, replay_until
             FROM 202_personalization_tokens WHERE token_hash = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 's', [$tokenHash]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null || $now > (int) $row['replay_until']) {
            return null;
        }

        return [
            'userId' => (int) $row['user_id'],
            'customerId' => (int) $row['customer_id'],
            'clickId' => $row['click_id'] !== null ? (int) $row['click_id'] : null,
        ];
    }

    /**
     * Delete up to $limit rows past their replay window (LtvMaintenance's
     * purge, which calls again while a call deletes $limit).
     */
    public function purgeExpired(int $now, int $limit): int
    {
        $stmt = $this->conn->prepareWrite(
            'DELETE FROM 202_personalization_tokens WHERE replay_until < ? LIMIT ?'
        );
        $this->conn->bind($stmt, 'ii', [$now, max(1, $limit)]);

        return $this->conn->executeUpdate($stmt);
    }

    /**
     * Remove all tokens (and their sealed snapshots) for a customer —
     * called from the GDPR-shaped erasure path.
     */
    public function eraseCustomerTokens(int $userId, int $customerId): void
    {
        $stmt = $this->conn->prepareWrite(
            'DELETE FROM 202_personalization_tokens WHERE customer_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /** Revoke stale or wrong-site offers without ever replacing the sealed data. */
    private function replay(array $snapshot, array $token, array $fields, array $landing, int $now): array
    {
        $result = array_intersect_key($snapshot, self::allowedPayloadKeys($fields));
        if (!isset($result['next_offer_name']) && !isset($result['next_offer_url'])) {
            return $result;
        }
        $repo = new MysqlOfferPoolRepository($this->conn);
        $userId = (int) $token['user_id'];
        $current = $repo->current($userId);
        if ($current === null && !isset($snapshot['_offer'])) {
            return $result;
        }
        if ($current !== null && isset($snapshot['_offer'])) {
            [$pool, $id, $shownAt] = $snapshot['_offer'];
            $landing['replay'] = ['pool' => $pool, 'campaign' => $id, 'at' => $shownAt];
            $decisions = $repo->decisions($userId, (int) $token['customer_id'], $current['policy'], $now, null, $landing);
            if (isset($decisions[$pool])) {
                $decision = $decisions[$pool];
                foreach ([$decision['offer'], ...$decision['alternatives']] as $offer) {
                    if ($offer && $offer['campaign_id'] === $id && $offer['name'] === $result['next_offer_name']
                        && $offer['url'] === ($result['next_offer_url'] ?? '')) {
                        return $result;
                    }
                }
            }
        }
        unset($result['next_offer_name'], $result['next_offer_url']);

        return $result;
    }

    /**
     * Build the payload strictly from the account allowlist. Unknown or
     * disallowed entries contribute nothing; an empty allowlist yields [].
     *
     * @return array<string, string>
     */
    private function buildPayload(
        int $userId,
        int $customerId,
        array $landing,
        int $now,
        ?array &$impression = null
    ): array {
        $fields = $this->allowedFields($userId);
        if ($fields === []) {
            return [];
        }

        $payload = [];

        $crmWanted = array_values(array_intersect($fields, self::ALLOWED_CRM_FIELDS));
        if ($crmWanted !== []) {
            // Column names come from the ALLOWED_CRM_FIELDS constant, never
            // from user input.
            $stmt = $this->conn->prepareRead(
                'SELECT ' . implode(', ', $crmWanted) . ' FROM 202_customers
                 WHERE customer_id = ? AND user_id = ? AND merged_into_customer_id IS NULL LIMIT 1'
            );
            $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row !== null) {
                foreach ($crmWanted as $column) {
                    $value = trim((string) ($row[$column] ?? ''));
                    if ($value !== '') {
                        $payload[$column] = $value;
                    }
                }
            }
        }

        // Next-offer recommendation (opt-in via 'rec:next_offer'): the
        // suggestion is computed at seal time and frozen into the snapshot
        // like every other field — replays keep showing the same offer.
        if (in_array('rec:next_offer', $fields, true)) {
            $recommendation = (new MysqlRecommendationRepository($this->conn))->nextOffer($userId, $customerId, $now, null, $landing);
            if ($recommendation !== null && $recommendation['name'] !== '') {
                $payload['next_offer_name'] = $recommendation['name'];
                if ($recommendation['url'] !== '') {
                    $payload['next_offer_url'] = $recommendation['url'];
                }

                // Hand the impression back to redeem(): it is recorded only
                // by the request that WINS the seal (one seal per token = one
                // distinct visit) — a concurrent loser would double-count.
                $impression = [
                    'campaign_id' => (int) $recommendation['campaign_id'],
                    'basis' => (string) ($recommendation['why']['basis'] ?? ''),
                    'pool' => $recommendation['why']['pool'] ?? null,
                ];
            }
        }

        foreach ($fields as $entry) {
            if (!str_starts_with($entry, 'cf:')) {
                continue;
            }
            $fieldKey = substr($entry, 3);
            $stmt = $this->conn->prepareRead(
                'SELECT f.field_type, v.value_text, v.value_number, v.value_date
                 FROM 202_customer_fields f
                 JOIN 202_customer_field_values v ON v.field_id = f.field_id AND v.customer_id = ?
                 WHERE f.user_id = ? AND f.field_key = ? LIMIT 1'
            );
            $this->conn->bind($stmt, 'iis', [$customerId, $userId, $fieldKey]);
            $row = $this->conn->fetchOne($stmt);
            if ($row === null) {
                continue;
            }
            $value = match ((string) $row['field_type']) {
                'number' => $row['value_number'] !== null ? rtrim(rtrim((string) $row['value_number'], '0'), '.') : '',
                'boolean' => $row['value_number'] !== null ? (((float) $row['value_number']) > 0 ? 'yes' : 'no') : '',
                'date' => $row['value_date'] !== null ? date('Y-m-d', (int) $row['value_date']) : '',
                default => trim((string) ($row['value_text'] ?? '')),
            };
            if ($value !== '') {
                // Custom fields live in their OWN 'cf_' payload namespace so a
                // custom field named like a CRM field (cf:city vs CRM city)
                // never shares a payload key with it. Sharing a key would make
                // field revocation leak: a snapshot sealed under one still
                // replays while the other's allowlist entry keeps that key
                // alive. Distinct keys keep each field's revocation independent.
                $payload[self::CUSTOM_FIELD_PAYLOAD_PREFIX . $fieldKey] = $value;
            }
        }

        return $payload;
    }

    /**
     * Map allowlist entries to the payload keys they emit, so a replayed
     * snapshot can be filtered against the CURRENT allowlist: CRM entries
     * are their own key, 'cf:<key>' emits '<key>', and 'rec:next_offer'
     * emits next_offer_name / next_offer_url.
     *
     * @param list<string> $fields
     * @return array<string, true>
     */
    private static function allowedPayloadKeys(array $fields): array
    {
        $keys = [];
        foreach ($fields as $entry) {
            if ($entry === 'rec:next_offer') {
                $keys['next_offer_name'] = true;
                $keys['next_offer_url'] = true;
            } elseif (str_starts_with($entry, 'cf:')) {
                // Custom fields emit 'cf_<key>' so they never collide with a
                // same-named CRM field's payload key (see buildPayload).
                $keys[self::CUSTOM_FIELD_PAYLOAD_PREFIX . substr($entry, 3)] = true;
            } else {
                $keys[$entry] = true;
            }
        }

        return $keys;
    }

    /**
     * Whether a raw token is still USABLE: redeemable (unsealed, inside the
     * first-use window) or replayable (sealed, inside the replay window).
     * The LP beacon reports its cookie token so a dead one — expired before
     * first use, or past replay — no longer blocks reminting for a
     * cookie-recognized visitor until the 30-day cookie drains.
     */
    public function tokenIsUsable(string $rawToken, int $now): bool
    {
        $rawToken = trim($rawToken);
        if (strlen($rawToken) < 40 || strlen($rawToken) > 64 || preg_match('/^[A-Za-z0-9_\-]+$/', $rawToken) !== 1) {
            return false;
        }

        return $this->hashIsUsable(hash('sha256', $rawToken, true), $now);
    }

    /**
     * Same usability check keyed by the token's sha256 digest (hex). The LP
     * beacon reports this digest instead of the raw token, so the 30-day
     * bearer capability never travels in a GET query string where web-server
     * / proxy / CDN logs would capture it — the digest cannot be replayed
     * against p13n.php or p13n_event.php, which require the raw token.
     */
    public function tokenHashIsUsable(string $hexHash, int $now): bool
    {
        $hexHash = strtolower(trim($hexHash));
        if (preg_match('/^[0-9a-f]{64}$/', $hexHash) !== 1) {
            return false;
        }

        return $this->hashIsUsable(hex2bin($hexHash), $now);
    }

    private function hashIsUsable(string $binaryHash, int $now): bool
    {
        $stmt = $this->conn->prepareRead(
            'SELECT first_use_deadline, replay_until, redeemed_at
             FROM 202_personalization_tokens WHERE token_hash = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 's', [$binaryHash]);
        $token = $this->conn->fetchOne($stmt);
        if ($token === null || $now > (int) $token['replay_until']) {
            return false;
        }

        return $token['redeemed_at'] !== null || $now <= (int) $token['first_use_deadline'];
    }

    /**
     * The alias type the request declares for its cust/customer_ref value,
     * mirroring ingest's default ('custom' when absent). Unlike the
     * authenticated API this is a public beacon, so an unknown type resolves
     * nothing (null) instead of throwing — the response stays uniform.
     */
    private function aliasTypeFromRequest(array $get): ?string
    {
        foreach (['cust_type', 'customer_ref_type'] as $key) {
            if (isset($get[$key]) && is_scalar($get[$key]) && trim((string) $get[$key]) !== '') {
                $type = strtolower(trim((string) $get[$key]));

                return in_array($type, MysqlCustomerRepository::ALIAS_TYPES, true) ? $type : null;
            }
        }

        return 'custom';
    }

    /**
     * Whether the request's cust_sig is the account's signature of this ref
     * under this type. A missing or malformed signature is refused before
     * the account's keys are read; the comparison is constant time
     * (CustomerId::verify). A key that cannot be read throws, so the caller
     * resolves nobody rather than trusting the ref.
     *
     * @param array<string, mixed> $get
     */
    private function refIsSigned(int $userId, string $type, string $ref, array $get): bool
    {
        $signature = $get['cust_sig'] ?? null;
        if (!is_string($signature) || preg_match('/^[0-9a-fA-F]{64}$/D', trim($signature)) !== 1) {
            return false;
        }
        $canonical = CustomerId::canonical($ref, $type);
        if ($canonical === null) {
            return false;
        }
        $this->identityKeys ??= new IdentityKeys($this->conn);

        $link = $this->identityKeys->forUser($userId)['link'];

        return CustomerId::verify($link, $canonical, $signature);
    }

    private function lookupAlias(int $userId, string $type, string $ref): ?int
    {
        if ($ref === '' || strlen($ref) > 255) {
            return null;
        }
        try {
            // Same canonical form ingest stores (email digests lowercased),
            // or an uppercase md5 from an email link would never match the
            // alias a pixel created. Public beacon: a malformed digest
            // resolves nobody instead of throwing — the response stays
            // uniform.
            $ref = MysqlCustomerRepository::canonicalizeAliasValue($type, $ref);
        } catch (\RuntimeException) {
            return null;
        }
        $hash = hash('sha256', $ref, true);
        $stmt = $this->conn->prepareRead(
            'SELECT customer_id FROM 202_customer_aliases
             WHERE user_id = ? AND alias_type = ? AND alias_hash = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'iss', [$userId, $type, $hash]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }

        return $this->followMergePointer((int) $row['customer_id']);
    }

    private function customerCParamPref(int $userId): int
    {
        $stmt = $this->conn->prepareRead(
            'SELECT user_ltv_customer_cparam FROM 202_users_pref WHERE user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row !== null ? (int) ($row['user_ltv_customer_cparam'] ?? 0) : 0;
    }

    private function followMergePointer(int $customerId): int
    {
        for ($hop = 0; $hop < 5; $hop++) {
            $stmt = $this->conn->prepareRead(
                'SELECT merged_into_customer_id FROM 202_customers WHERE customer_id = ? LIMIT 1'
            );
            $this->conn->bind($stmt, 'i', [$customerId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row === null || $row['merged_into_customer_id'] === null) {
                return $customerId;
            }
            $customerId = (int) $row['merged_into_customer_id'];
        }

        return $customerId;
    }
}
