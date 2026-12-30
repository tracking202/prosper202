<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

use Api\V3\Apps\Android\MatchState;
use Api\V3\Apps\Apple\SignatureState;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthSettings;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Destinations\DestinationStore;
use Prosper202\InboundLog\InboundLog;
use Prosper202\Lpo\PairingWebhook;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Notifications\PostbackSender;
use Prosper202\Notifications\NoticeQueue;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\Security\IntegrationSecretStore;
use Prosper202\Security\UnreadableSecret;

/**
 * Everything an account is connected to, in one shape: every integration of
 * the Registry, its postbacks and pixels, the postbacks and conversions it
 * sends to traffic sources and ad platforms, its webhooks, its mobile apps,
 * its ad platform accounts and its direct networks. Each with how it is
 * doing (Health), whether its secret is stored, what its test does and where
 * its log is.
 *
 * A role is answered what it may see on the connection's own page. A group
 * that cannot be read is named in `unread`, never answered as none; no
 * secret is answered, only whether one is stored and since when.
 */
final class Connections
{
    public const POSTBACKS = 'postbacks';
    public const TRAFFIC_SOURCES = 'traffic-sources';

    /** The kinds, in the order they are listed. */
    public const KINDS = ['integration', 'postbacks', 'traffic_sources', 'destination', 'webhook', 'ad_connection', 'app', 'network'];

    /** The kinds that have a row each, by what its key starts with. */
    private const NUMBERED = [
        'webhook' => 'webhook',
        'destination' => 'destination',
        'ad' => 'ad_connection',
        'app' => 'app',
        'network' => 'network',
    ];

    /** The log rows read for the health of everything that calls this install. */
    private const INBOUND_ROWS = 10000;
    public const EVENTS = 10;

    private const PAGE = '202-account/api-integrations.php';
    private const INBOUND_PAGE = 'tracking202/setup/inbound_log.php';
    private const OUTBOUND_PAGE = 'tracking202/setup/outbound_log.php';
    private const EXTENSIONS_PAGE = '202-account/extensions.php';
    private const DESTINATIONS_PAGE = 'tracking202/setup/destinations.php';

    private readonly Connection $conn;
    private readonly bool $integrations;
    private readonly bool $setup;
    /** Whether the role sees what is sent on each conversion (DeliveriesController::channelsFor()). */
    private readonly bool $deliveries;

    /** @var array<string, mixed>|null */
    private ?array $prefs = null;

    /** @var list<array{inbound_id: int, received_at: int, endpoint: string, outcome: string}>|null */
    private ?array $inbound = null;

    /** @param callable(string): bool $may whether the caller's role has a permission */
    public function __construct(private readonly \mysqli $db, private readonly int $userId, callable $may, private readonly ?int $now = null)
    {
        $this->conn = new Connection($db);
        $this->integrations = $may('access_to_api_integrations');
        $this->setup = $may('access_to_setup_section');
        $this->deliveries = $this->setup && $may('access_to_campaign_data');
    }

    /** Whether the role sees any connection. */
    public function any(): bool
    {
        return $this->integrations || $this->setup;
    }

    /** @return array{connections: list<array<string, mixed>>, unread: list<string>} */
    public function list(): array
    {
        $connections = [];
        $unread = [];
        foreach (self::KINDS as $kind) {
            if (!$this->sees($kind)) {
                continue;
            }
            try {
                array_push($connections, ...$this->ofKind($kind, null));
            } catch (\Throwable $e) {
                error_log('integrations: the ' . $kind . ' connections of account ' . $this->userId . ' could not be read: '
                    . $e->getMessage());
                $unread[] = $kind;
            }
        }

        return ['connections' => $connections, 'unread' => $unread];
    }

    /**
     * One connection with its newest events, or null when the account has
     * none by that key or its role may not see it.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $key): ?array
    {
        [$kind, $id] = self::parse($key) ?? [null, null];
        if ($kind === null || !$this->sees($kind)) {
            return null;
        }
        foreach ($this->ofKind($kind, $id) as $connection) {
            if ($connection['key'] === $key) {
                return $connection + ['events' => $this->events($connection)];
            }
        }

        return null;
    }

    /**
     * What a key names, or null when it is not one.
     *
     * @return array{string, int|null}|null the kind, and the id of a numbered one
     */
    public static function parse(string $key): ?array
    {
        if ($key === self::POSTBACKS) {
            return ['postbacks', null];
        }
        if ($key === self::TRAFFIC_SOURCES) {
            return ['traffic_sources', null];
        }
        if (Registry::find($key) !== null) {
            return ['integration', null];
        }
        if (preg_match('/^(webhook|destination|ad|app|network)-([1-9][0-9]{0,9})$/D', $key, $m) === 1) {
            return [self::NUMBERED[$m[1]], (int) $m[2]];
        }

        return null;
    }

    private function sees(string $kind): bool
    {
        return match ($kind) {
            'integration', 'postbacks', 'webhook', 'network' => $this->integrations,
            'traffic_sources', 'destination' => $this->deliveries,
            default => $this->setup,
        };
    }

    /** @return list<array<string, mixed>> */
    private function ofKind(string $kind, ?int $id): array
    {
        return match ($kind) {
            'integration' => array_map($this->integration(...), array_values(Registry::all())),
            'postbacks' => [$this->postbacks()],
            'traffic_sources' => [$this->trafficSources()],
            'webhook' => $this->webhooks($id),
            'destination' => $this->destinations($id),
            'app' => $this->apps($id),
            'ad_connection' => $this->adConnections($id),
            'network' => $this->networks($id),
            default => throw new \LogicException('no connection kind ' . $kind),
        };
    }

    /**
     * @param 'in'|'out' $direction
     * @param array<string, mixed>|null $secret null for a connection that has none
     * @param string|null $testSends what its test sends out; '' when it sends nothing; null when it has no test
     * @param array{api: string, page: string|null}|null $log
     * @return array<string, mixed>
     */
    private static function shape(string $key, string $kind, string $name, string $direction, Health $health, ?array $secret,
        ?string $testSends, ?array $log, string $settings): array
    {
        return ['key' => $key, 'kind' => $kind, 'name' => $name, 'direction' => $direction] + $health->toArray() + [
            'secret' => $secret,
            'test' => $testSends === null ? null : ['sends' => $testSends === '' ? null : $testSends],
            'log' => $log,
            'settings' => $settings,
        ];
    }

    /** @return array<string, mixed> */
    private function integration(Manifest $manifest): array
    {
        $prefs = $this->prefs();
        $account = new AccountSecret($this->conn, $this->userId, $manifest->secret);
        $secret = ['stored' => false, 'does' => $manifest->auth->value];
        $problem = null;
        try {
            $value = $account->open($prefs);
            $secret['stored'] = $account->usable($prefs);
            if (!$secret['stored'] && $value !== null && trim($value) !== '') {
                $problem = 'The saved ' . $manifest->secret->label . ' cannot be used. Save it again.';
            }
            $count = $manifest->secret->count($value);
            $secret += $count === null ? [] : ['count' => $count];
        } catch (UnreadableSecret $e) {
            error_log('integrations: ' . $e->getMessage());
            $secret['stored'] = null;
            $problem = 'The saved ' . $manifest->secret->label . ' cannot be read on this server. Save it again.';
        }
        if ($manifest->secret->isSealed()) {
            $marker = (new IntegrationSecretStore($this->conn))->marker($this->userId, $manifest->secret->name, $this->now());
            $secret += ['set_at' => $marker['set_at'] ?? null, 'previous_expires_at' => $marker['previous_expires_at'] ?? null];
        }
        if ($manifest->secret->verifiedColumn !== null) {
            $secret['verified'] = (int) ($prefs[$manifest->secret->verifiedColumn] ?? 0) === 1;
        }
        $problem ??= $secret['stored'] ? $manifest->card?->unavailable() : null;

        $inbound = $manifest->inbound;
        $set = $secret['stored'] === true;
        if ($inbound !== null) {
            // What came before the secret was removed is still its history.
            $health = $this->received([$manifest->id], $inbound->noun, true);
        } else {
            $channel = $manifest->outbound?->channel();
            $health = match (true) {
                !$set || $manifest->outbound === null => new Health(Health::NOT_SET_UP, ''),
                $channel !== null => $this->delivered($channel, null, 'notice'),
                default => $manifest->outbound->health($this->conn, $this->userId),
            };
        }
        $health = match (true) {
            $problem !== null => $health->but(Health::FAILING, $problem),
            !$set => $health->but(Health::NOT_SET_UP, 'No ' . $manifest->secret->label . ' is saved.'),
            default => $health,
        };

        return self::shape(
            $manifest->id,
            'integration',
            $manifest->name,
            $inbound === null ? 'out' : 'in',
            $health,
            $secret,
            $set ? ($manifest->outbound->testSends ?? '') : null,
            match (true) {
                $inbound !== null => $this->inboundLog($manifest->id),
                isset($channel) => $this->outboundLog($channel, null),
                default => null,
            },
            self::PAGE . '#' . $manifest->id
        );
    }

    /** @return array<string, mixed> */
    private function postbacks(): array
    {
        $health = $this->received(InboundLog::POSTBACK_ENDPOINTS, 'postback or pixel', false);
        $store = new PostbackAuthStore($this->conn);
        $mode = $store->mode($this->userId, $this->now());
        $secret = ['stored' => null, 'does' => match ($mode) {
            PostbackAuthMode::OFF => 'not required: every postback and pixel is accepted without it',
            PostbackAuthMode::TOKEN => 'refuses a postback or pixel that carries neither it nor a signature',
            PostbackAuthMode::SIGNED => 'is not enough: only a signed postback is accepted',
        } . ((new SavedPostbackStore($this->conn))->all($this->userId, $this->now()) === [] ? '' : '. A saved postback goes by its own setting')];
        try {
            $settings = $store->settings($this->userId, null, $this->now());
            $secret = ['stored' => $settings->token !== null] + $secret + self::tokenDates($settings, $this->now());
        } catch (\RuntimeException $e) {
            error_log('integrations: the postback token of account ' . $this->userId . ' could not be read: ' . $e->getMessage());
            $health = $health->but(Health::FAILING, 'The postback token could not be read. Open Postback authentication to make a new one.');
        }

        return self::shape(self::POSTBACKS, 'postbacks', 'Postbacks and pixels', 'in', $health, $secret, '',
            $this->inboundLog(null), self::PAGE . '#postback-auth');
    }

    /** @return array{set_at: int|null, previous_expires_at: int|null} */
    private static function tokenDates(PostbackAuthSettings $settings, int $now): array
    {
        return ['set_at' => $settings->tokenCreatedAt, 'previous_expires_at' => $settings->previousTokenValidUntil($now)];
    }

    /** @return array<string, mixed> */
    private function trafficSources(): array
    {
        $stmt = $this->conn->prepareRead('SELECT COUNT(*) AS n FROM 202_ppc_account_pixels AS p'
            . ' JOIN 202_ppc_accounts AS a ON a.ppc_account_id = p.ppc_account_id'
            . ' WHERE a.user_id = ? AND a.ppc_account_deleted = 0 AND p.pixel_type_id = 4');
        $this->conn->bind($stmt, 'i', [$this->userId]);
        $urls = (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
        $health = $this->delivered(DeliveryLog::POSTBACK, null, 'postback');
        if ($urls === 0) {
            $health = $health->but(Health::NOT_SET_UP, 'No traffic source account has a server postback URL.');
        }

        return self::shape(self::TRAFFIC_SOURCES, 'traffic_sources', 'Traffic source postbacks', 'out', $health, null, null,
            $this->outboundLog(DeliveryLog::POSTBACK, null), 'tracking202/setup/ppc_accounts.php');
    }

    /** @return list<array<string, mixed>> */
    private function webhooks(?int $id): array
    {
        // Read whole: extension_id arrives with 1.9.80's upgrade.
        $rows = $this->rows("SELECT *, webhook_secret <> '' AS secret_set FROM 202_ltv_webhooks", 'webhook_id', $id);
        $optimizer = PairingWebhook::webhookId((string) ($this->prefs()['lpo_bridge_config'] ?? ''));

        return array_map(function (array $row) use ($optimizer): array {
            $webhookId = (int) $row['webhook_id'];
            $extensions = MysqlWebhookRepository::isExtensions($row);
            $host = PostbackSender::origin((string) $row['webhook_url']);
            $health = $this->delivered(DeliveryLog::WEBHOOK, $webhookId, 'event');
            $off = MysqlWebhookRepository::offBecause((string) $row['status'], $extensions);
            // Stopped, not switched off by the operator: its events wait for a revival.
            $health = $off === null ? $health : $health->but(Health::FAILING, $off);
            $until = (int) ($row['previous_secret_expires_at'] ?? 0);

            return self::shape(
                'webhook-' . $webhookId,
                'webhook',
                match (true) {
                    $webhookId === $optimizer => 'Landing Page Optimizer',
                    $extensions => 'Extension at ' . $host,
                    default => 'Webhook to ' . $host,
                },
                'out',
                $health,
                ['stored' => (int) $row['secret_set'] === 1, 'does' => 'signs each event sent', 'set_at' => null,
                    'previous_expires_at' => $until > $this->now() ? $until : null],
                // Nothing goes to an extension while it is quarantined.
                $extensions && $row['status'] === 'disabled' ? null : 'one test event to its address',
                $this->outboundLog(DeliveryLog::WEBHOOK, $webhookId),
                match (true) {
                    $webhookId === $optimizer => self::PAGE . '#lpo',
                    $extensions => self::EXTENSIONS_PAGE,
                    default => 'tracking202/analyze/ltv.php?view=settings',
                }
            );
        }, $rows);
    }

    /** @return list<array<string, mixed>> */
    private function destinations(?int $id): array
    {
        $store = new DestinationStore($this->conn);
        $rows = $id === null ? $store->list($this->userId) : array_filter([$store->get($this->userId, $id)]);

        return array_values(array_map(function (array $row): array {
            $destinationId = (int) $row['destination_id'];
            $health = $this->delivered(DeliveryLog::DESTINATION, $destinationId, 'conversion');
            $health = match (true) {
                $row['status'] === 'needs_authorisation' => $health->but(Health::FAILING, 'Not connected yet: its conversions wait until you connect it.'),
                $row['status'] === 'needs_account' => $health->but(Health::FAILING, 'No account or conversion action is chosen, so its conversions wait.'),
                $row['status'] !== 'ready' => $health->but(Health::FAILING, 'Its saved credentials cannot be read. Save them again.'),
                !$row['enabled'] => $health->but(Health::OFF, 'Paused: conversions are not sent to it.'),
                $row['waiting'] !== null => $health->but(Health::FAILING, 'Its conversions are waiting for you: ' . DeliveryLog::shown((string) $row['waiting']['reason'])),
                default => $health,
            };

            return self::shape('destination-' . $destinationId, 'destination', (string) $row['name'], 'out', $health,
                ['stored' => $row['status'] === 'credentials_unreadable' ? null : $row['credentials_set'], 'does' => AuthMethod::API_KEY->value],
                'a made-up conversion to the platform\'s own test address, which counts nothing',
                $this->outboundLog(DeliveryLog::DESTINATION, $destinationId), self::DESTINATIONS_PAGE . '#d' . $destinationId);
        }, $rows));
    }

    /** @return list<array<string, mixed>> */
    private function adConnections(?int $id): array
    {
        $store = new AdConnectionStore($this->conn);
        $rows = $id === null ? $store->list($this->userId) : array_filter([$store->get($this->userId, $id)]);

        return array_values(array_map(static function (array $row): array {
            $connectionId = (int) $row['connection_id'];
            $error = $row['last_error'] === null ? null : DeliveryLog::shown((string) $row['last_error']);
            $health = match (true) {
                $row['status'] !== AdConnectionStore::STATUS_CONNECTED => new Health(Health::FAILING, $error ?? 'Its saved key cannot be used. Replace it.', lastOutAt: $row['checked_at']),
                $error !== null => new Health(Health::SOME_FAILED, 'The newest check could not be made: ' . $error, lastOutAt: $row['checked_at']),
                default => new Health(Health::WORKING, 'The key was accepted when it was last checked.', lastOutAt: $row['checked_at']),
            };

            return self::shape('ad-' . $connectionId, 'ad_connection', 'Ad account ' . $row['account']['name'], 'out', $health,
                ['stored' => $row['status'] === AdConnectionStore::STATUS_UNREADABLE ? null : in_array(true, $row['credentials_set'], true),
                    'does' => AuthMethod::API_KEY->value],
                'one request for your ad account\'s details', null, self::DESTINATIONS_PAGE);
        }, $rows));
    }

    /** @return list<array<string, mixed>> */
    private function apps(?int $id): array
    {
        $rows = $this->rows('SELECT registration_id AS id, platform, app_name FROM ' . TableRegistry::APP_REGISTRATIONS, 'registration_id', $id);

        return array_map(function (array $row): array {
            $appId = (int) $row['id'];
            $android = $row['platform'] === 'android';
            // Anyone can post to either address, so one that proves false says nothing of the app: it is
            // working while any recent one stood.
            $stmt = $this->conn->prepareRead($android
                ? 'SELECT received_at, match_state AS state FROM ' . TableRegistry::APP_INSTALLS
                    . ' WHERE registration_id = ? AND user_id = ? ORDER BY received_at DESC, install_row_id DESC LIMIT ?'
                : 'SELECT received_at, signature_state AS state FROM ' . TableRegistry::APP_POSTBACKS
                    . ' FORCE INDEX (user_registration) WHERE registration_id = ? AND user_id = ? ORDER BY postback_id DESC LIMIT ?');
            $this->conn->bind($stmt, 'iii', [$appId, $this->userId, Health::TRIES]);
            $false = $android
                ? [MatchState::BAD_TOKEN->value, MatchState::FOREIGN_CLICK->value, MatchState::IMPLAUSIBLE->value, MatchState::INTEGRITY_FAILED->value]
                : [SignatureState::INVALID->value];
            $seen = $this->conn->fetchAll($stmt);
            $failed = count(array_filter($seen, static fn (array $r): bool => in_array($r['state'], $false, true)));
            $what = $android ? 'install' : 'postback';
            [$status, $detail] = match (true) {
                $seen === [] => [Health::WAITING, 'Set up. No ' . $what . ' has arrived yet.'],
                $failed === count($seen) => [Health::FAILING, 'None of the newest ' . count($seen) . ' ' . $what . 's could be trusted.'],
                default => [Health::WORKING, 'Its ' . $what . 's arrive.'],
            };
            $health = new Health($status, $detail, $seen === [] ? null : (int) $seen[0]['received_at'], null, count($seen), $failed,
                $seen === [] ? null : (int) $seen[count($seen) - 1]['received_at']);

            return self::shape('app-' . $appId, 'app', (string) $row['app_name'], 'in', $health, null, null,
                ['api' => $android ? '/apps/' . $appId . '/installs' : '/apps/postbacks?registration_ids=' . $appId,
                    'page' => 'tracking202/analyze/mobile_apps.php'],
                'tracking202/setup/mobile_apps.php');
        }, $rows);
    }

    /** @return list<array<string, mixed>> */
    private function networks(?int $id): array
    {
        $rows = $id === null ? \Prosper202\Setup\DniNetworks::listFor($this->db, $this->userId)
            : array_filter([\Prosper202\Setup\DniNetworks::oneFor($this->db, $this->userId, $id)]);

        return array_values(array_map(static fn (array $row): array => self::shape(
            'network-' . $row['id'],
            'network',
            $row['name'],
            'out',
            $row['processed'] ? new Health(Health::NO_HISTORY, 'Its offers are imported. Prosper202 keeps no log of its requests to it.')
                : new Health(Health::WAITING, 'Its offers are still being imported.'),
            ['stored' => $row['keyHint'] !== 'Not saved', 'does' => AuthMethod::API_KEY->value],
            null,
            null,
            self::PAGE . '#dni'
        ), $rows));
    }

    /**
     * How the requests of these endpoints were answered. One that verified
     * and named no click is not a failure of the connection: the buyer did
     * not come through a tracker.
     *
     * @param non-empty-list<string> $endpoints
     * @param bool $verified whether the provider is known by its secret, so a request naming no click still came from it
     */
    private function received(array $endpoints, string $noun, bool $verified): Health
    {
        $tries = [];
        $newest = null;
        $clickless = 0;
        foreach ($this->inboundRows() as $row) {
            if (!in_array($row['endpoint'], $endpoints, true)) {
                continue;
            }
            $newest ??= $row;
            if ($verified && $row['outcome'] === OutcomeKind::NO_CLICK->value) {
                $clickless++;
                continue;
            }
            $tries[] = ['id' => $row['inbound_id'], 'ok' => in_array($row['outcome'], InboundLog::ACCEPTED_OUTCOMES, true), 'at' => $row['received_at']];
            if (count($tries) === Health::TRIES) {
                break;
            }
        }
        // An account at the log's cap has lost its oldest requests, whoever sent them.
        $pruned = $newest === null && count($this->inboundRows()) >= min(InboundLog::KEEP_PER_ACCOUNT, InboundLog::KEEP_REFUSED);
        $status = $pruned ? Health::NO_HISTORY : Health::statusOf(array_column($tries, 'ok'));
        $detail = match (true) {
            $pruned => 'Set up. None of the requests the log still keeps is from it.',
            $newest === null => 'Set up. The log has no ' . $noun . ' yet.',
            $tries === [] => 'The ' . $noun . 's arrive and verify, and none named a click, so none was recorded.',
            $tries[0]['ok'] => 'The newest ' . $noun . ' was accepted.',
            default => 'The newest ' . $noun . ' was refused.',
        };
        if ($tries !== [] && !$tries[0]['ok'] && $this->setup) {
            $reason = (new InboundLog($this->db))->reasonOf($this->userId, $tries[0]['id']);
            $detail = $reason === null || $reason === '' ? $detail : 'The newest ' . $noun . ' was refused: ' . $reason;
        }

        return self::counted($status, $detail, $tries, $newest['received_at'] ?? null, null);
    }

    private function delivered(string $channel, ?int $endpointId, string $noun): Health
    {
        $log = new DeliveryLog($this->db);
        $recent = $log->recent($this->userId, $channel, $endpointId, Health::TRIES);
        $tries = $recent['tries'];
        if ($tries === [] && !$recent['queued'] && in_array($channel, DeliveryLog::NOTICES, true)) {
            // Its log forgets: nothing in it is not nothing sent.
            return new Health(Health::NO_HISTORY, 'Set up. The log keeps '
                . intdiv(NoticeQueue::KEEP_SECONDS, 86400) . ' days of notices, and has none now.');
        }
        if ($tries === []) {
            return self::counted(Health::WAITING, $recent['queued']
                ? 'Its ' . $noun . 's are queued and go out within a minute or two.'
                : 'Set up. The log has nothing sent yet.', [], null, null);
        }
        $detail = 'The newest ' . $noun . ' went through.';
        if (!$tries[0]['ok']) {
            $row = $log->find($this->userId, $channel, $tries[0]['delivery_id']);
            $why = is_array($row) && $row['reason'] !== null ? ': ' . mb_strimwidth((string) $row['reason'], 0, 300, '…', 'UTF-8') : '.';
            $detail = 'The newest ' . $noun . ' did not go through' . $why;
        }

        return self::counted(Health::statusOf(array_column($tries, 'ok')), $detail, $tries, null, $recent['last_delivered_at']);
    }

    /** @param list<array{ok: bool, at: int, ...}> $tries newest first */
    private static function counted(string $status, string $detail, array $tries, ?int $lastInAt, ?int $lastOutAt): Health
    {
        return new Health($status, $detail, $lastInAt, $lastOutAt, count($tries),
            count(array_filter($tries, static fn (array $t): bool => !$t['ok'])),
            $tries === [] ? null : $tries[count($tries) - 1]['at']);
    }

    /**
     * The connection's newest events, in one shape whichever way they went;
     * null for one with no log, or a log the role may not open.
     *
     * @param array<string, mixed> $connection
     * @return list<array{at: int, event: string, ok: bool|null, status: string, reason: string|null}>|null
     */
    private function events(array $connection): ?array
    {
        [$kind, $id] = self::parse((string) $connection['key']) ?? [null, null];
        $channel = ['traffic_sources' => DeliveryLog::POSTBACK, 'webhook' => DeliveryLog::WEBHOOK, 'destination' => DeliveryLog::DESTINATION][$kind]
            ?? ($kind === 'integration' ? Registry::find((string) $connection['key'])?->outbound?->channel() : null);
        if ($channel !== null) {
            $page = (new DeliveryLog($this->db))->page($this->userId, [$channel], null, self::EVENTS, [], $id);

            return array_map(static fn (array $row): array => [
                'at' => $row['created_at'],
                'event' => $row['event'],
                'ok' => ['delivered' => true, 'failed' => false][$row['status']] ?? null,
                'status' => $row['status'],
                'reason' => $row['reason'],
            ], $page['rows']);
        }
        if (!$this->setup || $connection['direction'] !== 'in' || !in_array($kind, ['integration', 'postbacks'], true)) {
            return null;
        }
        $rows = (new InboundLog($this->db))->list($this->userId, false,
            ['endpoint' => $kind === 'postbacks' ? InboundLog::POSTBACK_ENDPOINTS : (string) $connection['key']], self::EVENTS);

        return array_map(static fn (array $row): array => [
            'at' => $row['received_at'],
            'event' => $row['endpoint'],
            'ok' => $row['accepted'],
            'status' => $row['outcome'],
            'reason' => $row['reason'] === '' ? null : $row['reason'],
        ], $rows);
    }

    /** @return array{api: string, page: string|null}|null null for a role that may not open it */
    private function inboundLog(?string $endpoint): ?array
    {
        $query = $endpoint === null ? '' : '?endpoint=' . $endpoint;

        return $this->setup ? ['api' => '/conversions/inbound-log' . $query, 'page' => self::INBOUND_PAGE . $query] : null;
    }

    /** @return array{api: string, page: string|null} */
    private function outboundLog(string $channel, ?int $endpointId): array
    {
        $query = '?channel=' . $channel . ($endpointId === null ? '' : '&endpoint_id=' . $endpointId);

        return ['api' => '/deliveries' . $query, 'page' => $this->setup ? self::OUTBOUND_PAGE . $query : null];
    }

    /** @return list<array{inbound_id: int, received_at: int, endpoint: string, outcome: string}> */
    private function inboundRows(): array
    {
        return $this->inbound ??= (new InboundLog($this->db))->newest($this->userId, self::INBOUND_ROWS);
    }

    /** @return array<string, mixed> the account's preferences the secrets and the pairing are read from */
    private function prefs(): array
    {
        if ($this->prefs === null) {
            $columns = ['lpo_bridge_config'];
            foreach (Registry::all() as $manifest) {
                $columns[] = $manifest->secret->isSealed() ? null : $manifest->secret->name;
                $columns[] = $manifest->secret->verifiedColumn;
            }
            $stmt = $this->conn->prepareRead('SELECT `' . implode('`, `', array_filter($columns)) . '` FROM 202_users_pref WHERE user_id = ? LIMIT 1');
            $this->conn->bind($stmt, 'i', [$this->userId]);
            $this->prefs = $this->conn->fetchOne($stmt) ?? [];
        }

        return $this->prefs;
    }

    /** @return list<array<string, mixed>> the account's rows of a table, or the one of $id */
    private function rows(string $select, string $idColumn, ?int $id): array
    {
        $stmt = $this->conn->prepareRead($select . ' WHERE user_id = ?' . ($id === null ? '' : " AND $idColumn = ?") . " ORDER BY $idColumn");
        $this->conn->bind($stmt, $id === null ? 'i' : 'ii', $id === null ? [$this->userId] : [$this->userId, $id]);

        return $this->conn->fetchAll($stmt);
    }

    private function now(): int
    {
        return $this->now ?? time();
    }
}
