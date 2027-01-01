<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\OfflineConversion\Consent;
use Prosper202\Security\MalformedSecretKey;
use Prosper202\Security\SealedSecret;

/**
 * An account's destinations (202_destinations): the one place they are
 * read and written, for the API, the Setup page and the worker.
 *
 * Credentials are sealed by SealedSecret (AES-256-GCM under a key minted
 * once in 202_deployment_secrets),
 * bound to the destination and its owner, and never served back; reads say
 * which credential fields are set.
 */
final class DestinationStore
{
    public const SECRET_NAME = 'destination_credential';
    public const MAX_PER_ACCOUNT = 25;
    /** The settings every type takes. */
    public const COMMON_SETTINGS = ['campaign_ids', 'send_user_data', 'consent', 'ip_address', RefundRate::SETTING];
    private const MAX_CAMPAIGNS = 500;
    private const AAD = 'p202-destination-credential-v1|';
    private const COLUMNS = 'destination_id, user_id, type, name, enabled, settings, credentials, created_at, updated_at';

    private ?string $key = null;

    /** @param array<string, DestinationType>|null $types */
    public function __construct(private readonly Connection $conn, private ?array $types = null)
    {
    }

    /** @return array<string, DestinationType> */
    public function types(): array
    {
        return $this->types ??= self::builtInTypes();
    }

    /** @return array<string, DestinationType> every type this install sends to */
    public static function builtInTypes(): array
    {
        return [
            Ga4Destination::TYPE => new Ga4Destination(),
            GoogleAdsDestination::TYPE => new GoogleAdsDestination(),
            OpenAiAdsDestination::TYPE => new OpenAiAdsDestination(),
            MetaCapiDestination::TYPE => new MetaCapiDestination(),
            TikTokEventsDestination::TYPE => new TikTokEventsDestination(),
            LinkedInCapiDestination::TYPE => new LinkedInCapiDestination(),
        ];
    }

    public function type(string $type): DestinationType
    {
        return $this->types()[$type] ?? throw new DestinationInputException('type', 'type must be one of: ' . implode(', ', array_keys($this->types())) . '.');
    }

    /** @return list<array<string, mixed>> */
    public function list(int $userId): array
    {
        $stmt = $this->conn->prepareRead('SELECT ' . self::COLUMNS . ' FROM `' . TableRegistry::DESTINATIONS . '` WHERE user_id = ? AND deleted_at IS NULL ORDER BY destination_id');
        $this->conn->bind($stmt, 'i', [$userId]);

        return array_map($this->shape(...), $this->conn->fetchAll($stmt));
    }

    /** @return array<string, mixed>|null */
    public function get(int $userId, int $destinationId): ?array
    {
        $row = $this->row($userId, $destinationId);

        return $row === null ? null : $this->shape($row);
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $credentials
     * @return array<string, mixed> the destination as get() shapes it
     */
    public function create(int $userId, string $type, string $name, array $settings, array $credentials, int $now): array
    {
        $adapter = $this->type($type);
        $name = self::name($name);
        if ($adapter instanceof GoogleAdsDestination && !array_key_exists(GoogleDataManager::SETTING, $settings)) {
            // A developer token says the project is one of the older ones the Google Ads API may still take uploads from.
            $settings[GoogleDataManager::SETTING] = ($credentials['developer_token'] ?? '') === '' ? GoogleDataManager::DATA_MANAGER : GoogleDataManager::GOOGLE_ADS;
        }
        [$settings, $credentials] = $this->settings($userId, $adapter, $settings, $credentials);
        $settings = self::strategySince($adapter, null, $settings, $now);
        $id = $this->atomically(function () use ($userId, $type, $name, $settings, $credentials, $now): int {
            $count = $this->conn->prepareWrite('SELECT COUNT(*) AS n FROM `' . TableRegistry::DESTINATIONS . '` WHERE user_id = ? AND deleted_at IS NULL FOR UPDATE');
            $this->conn->bind($count, 'i', [$userId]);
            if ((int) ($this->conn->fetchOne($count)['n'] ?? 0) >= self::MAX_PER_ACCOUNT) {
                throw new DestinationInputException('type', 'An account can have at most ' . self::MAX_PER_ACCOUNT . ' destinations; delete one first.');
            }
            $stmt = $this->conn->prepareWrite('INSERT INTO `' . TableRegistry::DESTINATIONS
                . "` (user_id, type, name, enabled, settings, credentials, created_at, updated_at) VALUES (?, ?, ?, 1, ?, '', ?, ?)");
            $this->conn->bind($stmt, 'isssii', [$userId, $type, $name, self::json($settings), $now, $now]);
            $id = $this->conn->executeInsert($stmt);
            $this->writeCredentials($userId, $id, (array) $credentials);

            return $id;
        });

        return $this->get($userId, $id) ?? throw new \RuntimeException('destination ' . $id . ' was created but cannot be read back');
    }

    /**
     * In a transaction of its own, or in the caller's when there is one (a setup that makes a destination and
     * records it under one lock): beginning another would commit the caller's (CLAUDE.md #13).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function atomically(callable $work): mixed
    {
        return $this->conn->inTransaction() ? $this->conn->joinTransaction($work) : $this->conn->transaction($work);
    }

    /**
     * Change what $patch names: name, enabled, settings (replaced whole) and
     * credentials (replaced whole; with $keepUnnamedCredentials, a credential
     * the patch leaves out keeps its stored value, as a form whose blank
     * secret means "keep" needs; with $keepUnnamedSettings, the same of a
     * setting). A setting kept as stored is not asked again whether the
     * campaigns and traffic source account it names are the account's: they
     * were when it was stored, and one deleted since does not stand in the
     * way of a new key. Null when the account has no such destination.
     *
     * @param array<string, mixed> $patch
     * @return array<string, mixed>|null
     */
    public function update(int $userId, int $destinationId, array $patch, int $now, bool $keepUnnamedCredentials = false, bool $keepUnnamedSettings = false): ?array
    {
        // Read and written under one row lock, so two concurrent changes cannot lose one (CLAUDE.md #36).
        $updated = $this->atomically(function () use ($userId, $destinationId, $patch, $now, $keepUnnamedCredentials, $keepUnnamedSettings): bool {
            $lock = $this->conn->prepareWrite('SELECT ' . self::COLUMNS . ' FROM `' . TableRegistry::DESTINATIONS . '` WHERE destination_id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE');
            $this->conn->bind($lock, 'ii', [$destinationId, $userId]);
            $row = $this->conn->fetchOne($lock);
            if ($row === null) {
                return false;
            }
            $name = (string) $row['name'];
            if (array_key_exists('name', $patch)) {
                $name = self::name(is_string($patch['name']) ? $patch['name'] : '');
            }
            $enabled = (int) $row['enabled'] === 1;
            if (array_key_exists('enabled', $patch)) {
                if (!is_bool($patch['enabled'])) {
                    throw new DestinationInputException('enabled', 'enabled must be true or false.');
                }
                $enabled = $patch['enabled'];
            }
            $storedJson = (string) $row['settings'];
            $credentials = null;
            if (array_key_exists('optimize', $patch)) {
                // The strategy alone (setStrategy()): the stored settings, read under this lock, keep the rest.
                if (array_key_exists('settings', $patch) || array_key_exists('credentials', $patch) || ($patch['optimize'] !== null && !is_array($patch['optimize']))) {
                    throw new DestinationInputException('optimize', 'optimize is an object, set apart from settings and credentials.');
                }
                self::checkStrategySnapshot(self::storedSettings($storedJson), $patch);
                $storedJson = self::json($this->withStrategy($userId, $row, $patch['optimize'], $now));
            } elseif (array_key_exists('settings', $patch) || array_key_exists('credentials', $patch)) {
                // A null is refused below, never read as "keep" (CLAUDE.md #4).
                $held = self::storedSettings($storedJson);
                $settings = array_key_exists('settings', $patch) ? $patch['settings'] : $held;
                if (array_key_exists('credentials', $patch) && !is_array($patch['credentials'])) {
                    throw new DestinationInputException('credentials', 'credentials must be an object; leave it out to keep the stored ones.');
                }
                $given = $patch['credentials'] ?? null;
                if (!is_array($settings) || ($given !== null && !is_array($given))) {
                    throw new DestinationInputException(is_array($settings) ? 'credentials' : 'settings', 'settings and credentials must be objects.');
                }
                $kept = [];
                if (!array_key_exists('settings', $patch)) {
                    $kept = array_keys($held);
                } elseif ($keepUnnamedSettings) {
                    $kept = array_keys(array_diff_key($held, $settings));
                    $settings += $held;
                }
                $adapter = $this->type((string) $row['type']);
                if ($adapter instanceof GoogleAdsDestination && isset($held[GoogleDataManager::SETTING]) && !array_key_exists(GoogleDataManager::SETTING, $settings)) {
                    // Which API it sends through changes only when asked: the other one needs its own permission.
                    $settings[GoogleDataManager::SETTING] = $held[GoogleDataManager::SETTING];
                }
                // The key is read (and minted, as writeCredentials() would) outside the forgiving decode, so a
                // lock error on that read reaches transaction() instead of being taken for unreadable ones.
                $stored = $given !== null && (string) $row['credentials'] !== ''
                    ? self::readableOrNone((string) $row['credentials'], $this->key(true), $destinationId, $userId)
                    : [];
                if ($given !== null && $keepUnnamedCredentials) {
                    $given += array_intersect_key($stored, array_flip($adapter->credentialKeys()));
                }
                [$settings, $credentials] = $this->settings($userId, $adapter, $settings, $given, $kept);
                $settings = self::strategySince($adapter, $held, $settings, $now);
                $storedJson = self::json($settings);
                if ($credentials !== null && $adapter instanceof AuthorisedDestination && $stored !== []) {
                    // Typed credentials never carry the grant; it stays while it is the same client's.
                    $credentials = $adapter->keptOnReplace($stored, $credentials);
                }
            }
            $update = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATIONS . '` SET name = ?, enabled = ?, settings = ?, updated_at = ?
                 WHERE destination_id = ? AND user_id = ? AND deleted_at IS NULL');
            $this->conn->bind($update, 'sisiii', [$name, $enabled ? 1 : 0, $storedJson, $now, $destinationId, $userId]);
            $this->conn->execute($update);
            if ($credentials !== null) {
                $this->writeCredentials($userId, $destinationId, $credentials);
            }
            if (array_key_exists('settings', $patch) || array_key_exists('credentials', $patch) || array_key_exists('optimize', $patch)) {
                // Conversions waiting for the operator to mend the destination go out with the next run.
                $this->releaseWaiting($userId, $destinationId, $now);
            }

            return true;
        });

        return $updated ? $this->get($userId, $destinationId) : null;
    }

    /**
     * Set a ChatGPT Ads destination's optimization strategy ($optimize, as
     * StrategySettings::validate() takes it; null takes it off) and keep its
     * other settings as stored, read under the update's row lock. Null when
     * the account has no such destination.
     *
     * @param array<string, mixed>|null $optimize
     * @param array<string, mixed> $guard Optional original strategy, including explicit absence.
     * @return array<string, mixed>|null
     */
    public function setStrategy(int $userId, int $destinationId, ?array $optimize, int $now, array $guard = []): ?array
    {
        $patch = ['optimize' => $optimize] + array_intersect_key($guard, ['expected_optimize' => true]);

        return $this->update($userId, $destinationId, $patch, $now);
    }

    /**
     * The strategy setStrategy() would store, checked as it checks it,
     * without writing: the dry run's answer. Null when the account has no
     * such destination.
     *
     * @param array<string, mixed>|null $optimize
     * @param array<string, mixed> $guard Optional original strategy, including explicit absence.
     * @return array{optimize: array<string, mixed>|null}|null
     */
    public function strategyPreview(int $userId, int $destinationId, ?array $optimize, int $now, array $guard = []): ?array
    {
        $row = $this->row($userId, $destinationId);
        if ($row === null) {
            return null;
        }
        self::checkStrategySnapshot(self::storedSettings((string) $row['settings']), $guard);
        $settings = $this->withStrategy($userId, $row, $optimize, $now);

        return ['optimize' => is_array($settings['optimize'] ?? null) ? $settings['optimize'] : null];
    }

    /**
     * A read followed by a full replacement must still refer to the same
     * strategy. Compare under the write lock on apply, even after a preview.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $guard
     */
    private static function checkStrategySnapshot(array $settings, array $guard): void
    {
        if (!array_key_exists('expected_optimize', $guard)) {
            return;
        }
        $expected = $guard['expected_optimize'];
        $current = $settings['optimize'] ?? null;
        // JSON object order can change on a round trip through a CLI map.
        if (is_array($expected) && is_array($current)) {
            ksort($expected);
            ksort($current);
        }
        if ($expected !== $current) {
            throw new DestinationInputException(
                'expected_optimize',
                'The saved strategy differs from the original. Read it again and submit a new change.'
            );
        }
    }

    /**
     * The row's stored settings with $optimize in place of its strategy. A
     * strategy that ends off keeps the rest as stored, unchecked: turning it
     * off must not fail on a campaign deleted since the settings were saved.
     * One that ends on is checked with every other setting, as a save is.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $optimize
     * @return array<string, mixed>
     */
    private function withStrategy(int $userId, array $row, ?array $optimize, int $now): array
    {
        $adapter = $this->type((string) $row['type']);
        if (!$adapter instanceof OpenAiAdsDestination) {
            throw new DestinationInputException('optimize', 'The optimization strategy is for a ChatGPT Ads destination; this one sends to ' . (string) $row['type'] . '.');
        }
        $stored = self::storedSettings((string) $row['settings']);
        $settings = $stored;
        unset($settings['optimize']);
        if ($optimize !== null) {
            $settings['optimize'] = $optimize;
        }
        $overrides = is_array($stored['event_types'] ?? null) ? array_values($stored['event_types']) : [];
        $types = array_values(array_unique(array_filter([$stored['event_type'] ?? null, ...$overrides], 'is_string')));
        $next = OpenAiStrategy\StrategySettings::validate($optimize, $types);
        if ($next !== null && $next['enabled'] === true) {
            [$settings] = $this->settings($userId, $adapter, $settings, null);
        } elseif ($next !== null) {
            $settings['optimize'] = $next;
        }

        return self::strategySince($adapter, $stored, $settings, $now);
    }

    /** Soft delete; what it had queued and not sent is cancelled. Whether there was one. */
    public function delete(int $userId, int $destinationId, int $now): bool
    {
        return $this->conn->transaction(function () use ($userId, $destinationId, $now): bool {
            $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATIONS . "` SET deleted_at = ?, enabled = 0, credentials = '' WHERE destination_id = ? AND user_id = ? AND deleted_at IS NULL");
            $this->conn->bind($stmt, 'iii', [$now, $destinationId, $userId]);
            if ($this->conn->executeUpdate($stmt) !== 1) {
                return false;
            }
            DestinationVerdicts::forget($this->conn, $userId, $destinationId);
            $cancel = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
                . "` SET status = 'cancelled', last_error = 'the destination was deleted before this was sent' WHERE destination_id = ? AND user_id = ? AND status = 'pending'");
            $this->conn->bind($cancel, 'ii', [$destinationId, $userId]);
            $this->conn->executeUpdate($cancel);

            return true;
        });
    }

    /**
     * Store the grant the platform's consent screen gave (AuthorisedDestination),
     * beside the typed credentials, and make the destination's waiting
     * conversions due now. $about is what the platform said of the grant,
     * kept with it. False when the account has no such destination.
     *
     * @param array<string, string> $about
     */
    public function authorise(int $userId, int $destinationId, #[\SensitiveParameter] string $grant, int $now, array $about = []): bool
    {
        return $this->conn->transaction(function () use ($userId, $destinationId, $grant, $now, $about): bool {
            $lock = $this->conn->prepareWrite('SELECT ' . self::COLUMNS . ' FROM `' . TableRegistry::DESTINATIONS . '` WHERE destination_id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE');
            $this->conn->bind($lock, 'ii', [$destinationId, $userId]);
            $row = $this->conn->fetchOne($lock);
            if ($row === null || !$this->type((string) $row['type']) instanceof AuthorisedDestination) {
                return false;
            }
            $sealed = (string) $row['credentials'];
            $credentials = $sealed === '' ? [] : self::decode(self::open($sealed, $this->key(false), $destinationId, $userId));
            $credentials = $about + [AuthorisedDestination::GRANT => $grant] + $credentials;
            $this->writeCredentials($userId, $destinationId, $credentials);
            $touch = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATIONS . '` SET updated_at = ? WHERE destination_id = ? AND user_id = ?');
            $this->conn->bind($touch, 'iii', [$now, $destinationId, $userId]);
            $this->conn->execute($touch);
            $this->releaseWaiting($userId, $destinationId, $now);

            return true;
        });
    }

    /** The destination's waiting conversions and corrections made due now (one still too recent for its platform just waits again, uncounted). */
    private function releaseWaiting(int $userId, int $destinationId, int $now): void
    {
        $due = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET next_attempt_at = ? WHERE destination_id = ? AND user_id = ? AND status = 'pending' AND kind IN ('conversion', 'correction') AND next_attempt_at > ?");
        $this->conn->bind($due, 'iiii', [$now, $destinationId, $userId, $now]);
        $this->conn->executeUpdate($due);
    }

    /** How many conversions the destination has still to send; what is sent is read from its settings then. */
    public function queued(int $userId, int $destinationId): int
    {
        $stmt = $this->conn->prepareWrite('SELECT COUNT(*) AS n FROM `' . TableRegistry::DESTINATION_DELIVERIES
            . "` WHERE destination_id = ? AND user_id = ? AND status = 'pending' AND kind = 'conversion'");
        $this->conn->bind($stmt, 'ii', [$destinationId, $userId]);

        return (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
    }

    /** The key OAuth states are signed with: derived from the credential key, never the key itself. */
    public function stateKey(): string
    {
        return hash_hkdf('sha256', $this->key(true), 32, 'p202-destination-oauth-state-v1');
    }

    /**
     * A destination as the worker sends with it: settings decoded and
     * credentials opened; null when it is gone.
     *
     * @return array{destination_id: int, user_id: int, type: string, enabled: bool, settings: array<string, mixed>, credentials: array<string, mixed>}|null
     * @throws \RuntimeException when a stored row cannot be read (CLAUDE.md #11)
     */
    public function forSending(int $userId, int $destinationId): ?array
    {
        $row = $this->row($userId, $destinationId);
        if ($row === null) {
            return null;
        }
        $sealed = (string) $row['credentials'];
        $credentials = $sealed === '' ? [] : self::decode(self::open($sealed, $this->key(false), $destinationId, $userId));

        return [
            'destination_id' => $destinationId,
            'user_id' => $userId,
            'type' => (string) $row['type'],
            'enabled' => (int) $row['enabled'] === 1,
            'settings' => self::storedSettings((string) $row['settings']),
            'credentials' => $credentials,
        ];
    }

    /** @return list<int>|null Only a stored empty list means every campaign. */
    public static function storedCampaigns(string $json): ?array
    {
        // Decoding objects as arrays here would turn an empty object into an empty list.
        $ids = json_decode($json, false, 32)->campaign_ids ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > self::MAX_CAMPAIGNS) {
            return null;
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                return null;
            }
        }

        return $ids;
    }

    /**
     * The campaigns read settings name; empty for every campaign.
     *
     * @param array<string, mixed> $settings
     * @return list<int>
     * @throws DestinationInputException for a list that cannot be read, which is not "every campaign"
     */
    public static function campaignsOf(array $settings): array
    {
        $ids = $settings['campaign_ids'] ?? null;
        if (!is_array($ids)) {
            throw new DestinationInputException('settings.campaign_ids', 'This destination\'s campaign filter cannot be read; save its campaigns again.');
        }

        return array_values(array_filter($ids, 'is_int'));
    }

    /** @return array<string, mixed> */
    private static function storedSettings(string $json): array
    {
        $settings = self::decode($json);
        $settings['campaign_ids'] = self::storedCampaigns($json);

        return $settings;
    }

    /**
     * The framework's settings (campaign_ids, send_user_data, consent, ip_address, refund_rate) and the type's.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed>|null $credentials
     * @param list<int|string> $kept the settings that are as stored: whose the ids in them are is not asked again
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    private function settings(int $userId, DestinationType $adapter, array $settings, ?array $credentials, array $kept = []): array
    {
        // A key nobody reads is refused, not dropped (CLAUDE.md #4).
        foreach ([['settings', $settings, [...self::COMMON_SETTINGS, ...$adapter->settingKeys()]], ['credentials', $credentials ?? [], $adapter->credentialKeys()]] as [$what, $given, $known]) {
            foreach (array_keys($given) as $key) {
                if (!in_array($key, $known, true)) {
                    throw new DestinationInputException($what . '.' . $key, $what . '.' . $key . ' is not a field this destination takes; it takes ' . implode(', ', $known) . '.');
                }
            }
        }
        if ($adapter instanceof MetaCapiDestination && ($settings['action_source'] ?? '') === '') {
            // Chosen from the account's sales, as Setup › Destinations' default is: a website event fails
            // unsent for every sale that came by postback or API.
            $settings['action_source'] = MetaCapiDestination::actionSourceFor($this->conn, $userId, ($settings['send_user_data'] ?? false) === true, time(),
                is_array($settings['campaign_ids'] ?? null) ? $settings['campaign_ids'] : [])['action_source'];
        }
        [$own, $credentials] = $adapter->validate($settings, $credentials);
        $campaigns = array_key_exists('campaign_ids', $settings) ? $settings['campaign_ids'] : [];
        if (!is_array($campaigns) || !array_is_list($campaigns) || count($campaigns) > self::MAX_CAMPAIGNS) {
            throw new DestinationInputException('settings.campaign_ids', 'campaign_ids must be a list of campaign ids (empty for every campaign).');
        }
        $ids = [];
        foreach ($campaigns as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new DestinationInputException('settings.campaign_ids', 'campaign_ids must hold campaign ids (p202 campaign list).');
            }
            $ids[$id] = $id;
        }
        // A type's per-campaign mapping names campaigns too (Google Ads' conversion action, ChatGPT Ads' event type).
        foreach ([
            'campaign_ids' => array_values($ids),
            'campaign_conversion_actions' => array_map('intval', array_keys((array) ($own['campaign_conversion_actions'] ?? []))),
            'event_types' => array_map('intval', array_keys((array) ($own['event_types'] ?? []))),
        ] as $key => $named) {
            if (!in_array($key, $kept, true)) {
                $this->ownCampaigns($userId, $named, 'settings.' . $key);
            }
        }
        if (isset($own['ppc_account_id']) && !in_array('ppc_account_id', $kept, true)) {
            $this->ownTrafficSource($userId, (int) $own['ppc_account_id']);
        }
        // Absent takes the default; a null is refused, never read as one (CLAUDE.md #4).
        $sendUserData = array_key_exists('send_user_data', $settings) ? $settings['send_user_data'] : false;
        if (!is_bool($sendUserData)) {
            throw new DestinationInputException('settings.send_user_data', 'send_user_data must be true or false.');
        }
        $consent = $settings['consent'] ?? [];
        if (!$adapter->takesConsent() && $consent !== [] && $consent !== null) {
            throw new DestinationInputException('settings.consent', 'consent is not a setting this destination takes: its platform takes no ad_user_data or ad_personalization signal.');
        }
        if (!is_array($consent) || array_diff(array_keys($consent), ['ad_user_data', 'ad_personalization']) !== []) {
            throw new DestinationInputException('settings.consent', 'consent may hold ad_user_data and ad_personalization.');
        }
        foreach ($consent as $signal => $value) {
            if ($value !== null && !in_array($value, Consent::values(), true)) {
                throw new DestinationInputException('settings.consent.' . $signal, 'consent.' . $signal . ' must be one of: ' . implode(', ', Consent::values()) . ', or null.');
            }
        }

        $ip = array_key_exists('ip_address', $settings) ? $settings['ip_address'] : VisitorIp::FULL;
        if (!is_string($ip) || !in_array($ip, VisitorIp::VALUES, true)) {
            throw new DestinationInputException('settings.ip_address', 'ip_address must be one of: ' . implode(', ', VisitorIp::VALUES) . '.');
        }

        // Absent, the account's learned rate (or the default) applies; a fixed one is kept only when given.
        $refundRate = null;
        if (array_key_exists(RefundRate::SETTING, $settings)) {
            if ($adapter instanceof CorrectingDestination) {
                throw new DestinationInputException('settings.' . RefundRate::SETTING, RefundRate::SETTING . ' is not a setting this destination takes: '
                    . $adapter->platform() . ' takes each refund back, so its sales go at their value.');
            }
            $refundRate = RefundRate::parse($settings[RefundRate::SETTING]);
        }

        return [$own + [
            'campaign_ids' => array_values($ids),
            'send_user_data' => $sendUserData,
            'consent' => array_filter($consent, static fn ($v): bool => $v !== null),
        ] + ($ip === VisitorIp::FULL ? [] : ['ip_address' => $ip])
          + ($refundRate === null ? [] : [RefundRate::SETTING => $refundRate]), $credentials];
    }

    /**
     * A stored id is a claim about ownership (CLAUDE.md #27).
     *
     * @param list<int> $ids
     */
    private function ownCampaigns(int $userId, array $ids, string $field): void
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }
        $stmt = $this->conn->prepareRead('SELECT COUNT(*) AS n FROM 202_aff_campaigns WHERE user_id = ? AND aff_campaign_deleted = 0 AND aff_campaign_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$userId, ...$ids]);
        if ((int) ($this->conn->fetchOne($stmt)['n'] ?? 0) !== count($ids)) {
            $name = substr($field, strlen('settings.'));
            throw new DestinationInputException($field, $name . ' names a campaign that is not one of yours (p202 campaign list).');
        }
    }

    /** A traffic source account a setting names is the account's own (CLAUDE.md #27). */
    private function ownTrafficSource(int $userId, int $ppcAccountId): void
    {
        $stmt = $this->conn->prepareRead('SELECT COUNT(*) AS n FROM 202_ppc_accounts WHERE ppc_account_id = ? AND user_id = ? AND ppc_account_deleted = 0');
        $this->conn->bind($stmt, 'ii', [$ppcAccountId, $userId]);
        if ((int) ($this->conn->fetchOne($stmt)['n'] ?? 0) !== 1) {
            throw new DestinationInputException('settings.ppc_account_id', 'ppc_account_id names a traffic source account that is not one of yours (p202 ppc-account list).');
        }
    }

    /** @return array<string, mixed>|null */
    private function row(int $userId, int $destinationId): ?array
    {
        $stmt = $this->conn->prepareRead('SELECT ' . self::COLUMNS . ' FROM `' . TableRegistry::DESTINATIONS . '` WHERE destination_id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1');
        $this->conn->bind($stmt, 'ii', [$destinationId, $userId]);

        return $this->conn->fetchOne($stmt);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shape(array $row): array
    {
        try {
            $settings = self::storedSettings((string) $row['settings']);
        } catch (\JsonException | \RuntimeException) {
            // One unreadable row is shown as such, not a failed list (CLAUDE.md #24).
            error_log('destinations: the settings of destination ' . (int) $row['destination_id'] . ' cannot be read');
            $settings = ['settings_invalid' => true];
        }

        return [
            'destination_id' => (int) $row['destination_id'],
            'type' => (string) $row['type'],
            'name' => (string) $row['name'],
            'enabled' => (int) $row['enabled'] === 1,
            'settings' => $settings === [] ? new \stdClass() : $settings,
            'credentials_set' => (string) $row['credentials'] !== '',
            'status' => $this->status($row),
            'waiting' => $this->waiting((int) $row['user_id'], (int) $row['destination_id'], time()),
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    /**
     * ready, or needs_authorisation (an AuthorisedDestination without its
     * grant: its conversions wait), or needs_account (a connected Google Ads
     * destination with no customer or conversion action picked yet: they
     * wait too), or credentials_unreadable.
     *
     * @param array<string, mixed> $row
     */
    private function status(array $row): string
    {
        $adapter = $this->types()[(string) $row['type']] ?? null;
        if ($adapter === null) {
            return 'ready';
        }
        if (!$adapter instanceof AuthorisedDestination) {
            return $this->configured($adapter, $row);
        }
        $sealed = (string) $row['credentials'];
        $credentials = [];
        if ($sealed !== '') {
            // The key is read outside the forgiving catch: a database error on that read reaches the caller,
            // and is never shown as unreadable credentials, whose repair (typing them again) drops the grant.
            try {
                $key = $this->key(false);
            } catch (DestinationKeyMissing) {
                return 'credentials_unreadable';
            }
            $credentials = self::opened($sealed, $key, (int) $row['destination_id'], (int) $row['user_id']);
            if ($credentials === null) {
                // One unreadable row is shown as such, not a failed list (CLAUDE.md #24).
                return 'credentials_unreadable';
            }
        }

        try {
            $settings = self::decode((string) $row['settings']);
        } catch (\JsonException | \RuntimeException) {
            // Unreadable settings are shown as such by shape().
            $settings = [];
        }
        if (!$adapter->authorised($settings, $credentials)) {
            return 'needs_authorisation';
        }

        return $this->configured($adapter, $row);
    }

    /** @param array<string, mixed> $row */
    private function configured(DestinationType $adapter, array $row): string
    {
        try {
            return $adapter->configured(self::storedSettings((string) $row['settings'])) ? 'ready' : 'needs_account';
        } catch (\JsonException | \RuntimeException) {
            // Unreadable settings are shown as such by shape().
            return 'ready';
        }
    }

    /**
     * The latest wait only the operator ends (SendResult::FOR_OPERATOR: not
     * connected, a token Google has not approved, a missing conversion
     * action), while conversions or corrections are held by it; null when none is. Saving
     * the destination or connecting it again makes them due, which ends it.
     *
     * @return array{reason: string, status_code: int|null, until: int}|null
     */
    private function waiting(int $userId, int $destinationId, int $now): ?array
    {
        // status_next first: only rows waiting now are read, however long the log.
        $stmt = $this->conn->prepareRead('SELECT last_error, last_status_code, next_attempt_at FROM `' . TableRegistry::DESTINATION_DELIVERIES
            . "` WHERE status = 'pending' AND next_attempt_at > ? AND destination_id = ? AND user_id = ? AND kind IN ('conversion', 'correction') AND last_error LIKE ?
             ORDER BY delivery_id DESC LIMIT 1");
        $this->conn->bind($stmt, 'iiis', [$now, $destinationId, $userId, SendResult::FOR_OPERATOR . '%']);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }

        return [
            'reason' => substr((string) $row['last_error'], strlen(SendResult::FOR_OPERATOR)),
            'status_code' => $row['last_status_code'] === null ? null : (int) $row['last_status_code'],
            'until' => (int) $row['next_attempt_at'],
        ];
    }

    /** @param array<string, mixed> $credentials */
    private function writeCredentials(int $userId, int $destinationId, array $credentials): void
    {
        $sealed = $credentials === [] ? '' : self::seal(self::json($credentials), $this->key(true), $destinationId, $userId);
        $update = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATIONS . '` SET credentials = ? WHERE destination_id = ? AND user_id = ? AND deleted_at IS NULL');
        $this->conn->bind($update, 'sii', [$sealed, $destinationId, $userId]);
        $this->conn->execute($update);
    }

    private static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DestinationInputException('name', 'name is required, at most 100 characters.');
        }

        return $name;
    }

    /** @param array<string, mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value === [] ? new \stdClass() : $value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Sealed credentials decrypted and decoded, or [] when they cannot be: unreadable ones are replaced, since typing
     * them again is how they are mended. Pure (no database work), so its catch cannot swallow a lock error.
     *
     * @return array<string, mixed>
     */
    private static function readableOrNone(string $sealed, #[\SensitiveParameter] string $key, int $destinationId, int $userId): array
    {
        return self::opened($sealed, $key, $destinationId, $userId) ?? [];
    }

    /**
     * Sealed credentials decrypted and decoded, or null when they cannot be. Pure (no database work), so its catch
     * cannot swallow a lock error.
     *
     * @return array<string, mixed>|null
     */
    private static function opened(string $sealed, #[\SensitiveParameter] string $key, int $destinationId, int $userId): ?array
    {
        try {
            return self::decode(self::open($sealed, $key, $destinationId, $userId));
        } catch (\JsonException | \RuntimeException) {
            return null;
        }
    }

    /**
     * The ChatGPT Ads optimization strategy's `since`: kept while the
     * strategy stays on, set when it is switched on (StrategySettings::withSince()).
     *
     * @param array<string, mixed>|null $stored
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function strategySince(DestinationType $adapter, ?array $stored, array $settings, int $now): array
    {
        if (!$adapter instanceof OpenAiAdsDestination) {
            return $settings;
        }
        $was = is_array($stored['optimize'] ?? null) ? $stored['optimize'] : null;
        $next = OpenAiStrategy\StrategySettings::withSince($was, is_array($settings['optimize'] ?? null) ? $settings['optimize'] : null, $now);
        unset($settings['optimize']);
        if ($next !== null) {
            $settings['optimize'] = $next;
        }

        return $settings;
    }

    /** @return array<string, mixed> */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('a stored destination field is not a JSON object');
        }

        return $decoded;
    }

    public static function seal(#[\SensitiveParameter] string $plaintext, #[\SensitiveParameter] string $key, int $destinationId, int $userId): string
    {
        return SealedSecret::seal($plaintext, $key, self::AAD . $destinationId . '|' . $userId, 'Encrypting the destination\'s credentials failed');
    }

    /** @throws \RuntimeException for a value that is not v1, or whose tag does not verify for this destination */
    public static function open(string $sealed, #[\SensitiveParameter] string $key, int $destinationId, int $userId): string
    {
        return SealedSecret::open(
            $sealed,
            $key,
            self::AAD . $destinationId . '|' . $userId,
            'The stored credentials of destination ' . $destinationId . ' are not a v1 ciphertext',
            'The stored credentials of destination ' . $destinationId . ' do not decrypt (wrong key, altered, or copied from another destination); set them again'
        );
    }

    /**
     * The key; minted first when $mint and absent. An existing key is never replaced.
     *
     * @throws DestinationKeyMissing when there is no well-formed key (a database error is thrown as itself)
     */
    private function key(bool $mint): string
    {
        if ($this->key !== null) {
            return $this->key;
        }
        if ($mint) {
            SealedSecret::mintKey($this->conn, self::SECRET_NAME);
        }
        try {
            $key = SealedSecret::readKey($this->conn, self::SECRET_NAME);
        } catch (MalformedSecretKey) {
            $key = null;
        }
        if ($key === null) {
            throw new DestinationKeyMissing('The destinations\' credential key is missing from 202_deployment_secrets or is not 64 lower-case hex characters; set the credentials again');
        }

        // Only a plain read is kept. A minting call may have read its own uncommitted INSERT, or a key a second
        // call in the same transaction read back after the first minted it; either may be rolled back (CLAUDE.md #11).
        return $mint ? $key : $this->key = $key;
    }
}
