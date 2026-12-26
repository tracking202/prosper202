<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NothingToUpdateException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\RequestFlag;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Alerts\AlertRun;
use Prosper202\Alerts\AlertSettings;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Database\Connection;
use Prosper202\Links\LinkProbe;
use Prosper202\Links\LinkWatchStore;
use Prosper202\Links\WatchedLinks;

/**
 * /users/{id}/alert-settings and /users/{id}/alerts: an account's money-loss
 * alerts, as Personal settings' card shows and changes them, through the
 * same rule (AlertSettings::fromInput()) and store. The routes ask what the
 * page asks (Auth::requirePersonalSettingsOf()).
 */
final class AlertsController
{
    private const SWITCHES = AlertSettings::SWITCHES;
    private const NUMBERS = ['gap_multiple', 'min_conversions', 'daily_cost_cap'];
    /** What GET answers beside the settings, accepted back unchanged by PUT. */
    private const READ_ONLY = ['delivers_to', 'limits'];

    private const DELIVERY = [
        MysqlAlertStore::NOT_TRIED => 'not_tried',
        MysqlAlertStore::SENT => 'sent',
        MysqlAlertStore::FAILED => 'failed',
        MysqlAlertStore::NOWHERE => 'nowhere',
    ];

    private readonly Connection $conn;
    private readonly MysqlAlertStore $store;

    public function __construct(\mysqli $db)
    {
        $this->conn = new Connection($db);
        $this->store = new MysqlAlertStore($this->conn);
    }

    /** @return array{data: array<string, mixed>} */
    public function settings(int $userId): array
    {
        $contact = (new AlertNotifier($this->conn))->contact($userId);

        return ['data' => [
            ...self::shown($this->store->settings($userId)),
            // A webhook URL and a bot are credentials: said only as set or not.
            'delivers_to' => [
                'email' => $contact['email'] === '' ? null : $contact['email'],
                'slack' => $contact['slack'] !== '',
                'telegram' => $contact['telegram'],
            ],
            'limits' => [
                'gap_multiple' => ['min' => AlertSettings::GAP_MULTIPLE_MIN, 'max' => AlertSettings::GAP_MULTIPLE_MAX],
                'min_conversions' => ['min' => AlertSettings::MIN_CONVERSIONS_MIN, 'max' => AlertSettings::MIN_CONVERSIONS_MAX],
                'daily_cost_cap' => ['min' => 0, 'max' => AlertSettings::COST_CAP_MAX],
                'defaults' => self::shown(AlertSettings::defaults()),
            ],
        ]];
    }

    /**
     * Change the settings given; the rest keep their values. A key GET
     * answers that this does not write is accepted with GET's value, so a GET
     * body goes back whole, and refused with any other.
     *
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function updateSettings(int $userId, array $payload): array
    {
        $changed = $this->changed($userId, $payload);
        $this->store->saveSettings($userId, $changed);

        try {
            return $this->settings($userId);
        } catch (\Throwable $e) {
            throw new WriteCommittedException('alert settings', $e);
        }
    }

    /**
     * What updateSettings() would store for the settings given.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function planned(int $userId, array $payload): array
    {
        $changed = $this->changed($userId, $payload);

        return array_intersect_key(self::shown($changed), $payload);
    }

    /** @param array<array-key, mixed> $payload */
    private function changed(int $userId, array $payload): AlertSettings
    {
        PayloadKeys::refuseUnknown(
            $payload,
            [...self::SWITCHES, ...self::NUMBERS, ...self::READ_ONLY],
            'the alert settings'
        );
        $current = $this->settings($userId)['data'];
        $errors = [];
        foreach (self::READ_ONLY as $key) {
            if (array_key_exists($key, $payload) && !PayloadKeys::same($payload[$key], $current[$key])) {
                $errors[$key] = $key === 'delivers_to'
                    ? 'is read-only: the email address is set with PUT /users/{id}, the Slack webhook and the Telegram bot with PUT /users/{id}/preferences'
                    : 'is read-only';
            }
        }
        $input = [];
        foreach ([...self::SWITCHES, ...self::NUMBERS] as $key) {
            $input[$key] = self::asInput($payload[$key] ?? $current[$key], in_array($key, self::SWITCHES, true));
            // Null, and the blank a form reads as no cap, name no value here.
            if (array_key_exists($key, $payload) && ($payload[$key] === null || $payload[$key] === '')) {
                $input[$key] = null;
            }
        }
        [$settings, $ruleErrors] = AlertSettings::fromInput($input);
        foreach (self::SWITCHES as $key) {
            if (isset($ruleErrors[$key])) {
                $ruleErrors[$key] = RequestFlag::ACCEPTED;
            }
        }
        PayloadKeys::refuse($errors + $ruleErrors);
        if ($settings === null) {
            throw new \LogicException('AlertSettings::fromInput() refused without a reason');
        }
        if (array_intersect_key($payload, array_flip([...self::SWITCHES, ...self::NUMBERS])) === []) {
            throw new NothingToUpdateException(
                'No settings to update: send ' . implode(', ', self::SWITCHES) . ', ' . implode(', ', self::NUMBERS)
            );
        }

        return $settings;
    }

    /**
     * The alerts raised, the latest seen first, dismissed ones included, as
     * the settings card lists them.
     *
     * @param array<array-key, mixed> $params
     * @return array{data: list<array<string, mixed>>, days: int, limit: int, truncated: bool}
     */
    public function list(int $userId, array $params): array
    {
        PayloadKeys::refuseUnknown($params, ['days', 'limit'], 'the alert list');
        $days = QueryInt::param(
            $params,
            'days',
            MysqlAlertStore::LISTED_DAYS,
            1,
            AlertRun::LOG_DAYS,
            'days back; an alert is kept this long after its problem was last seen'
        );
        $limit = QueryInt::param($params, 'limit', MysqlAlertStore::LISTED, 1, 200, 'alerts to list');
        $now = time();
        $alerts = $this->store->recent($userId, $now - $days * 86400, $limit + 1);

        return [
            'data' => array_map(
                static fn (array $alert): array => self::alert($alert, $now),
                array_slice($alerts, 0, $limit)
            ),
            'days' => $days,
            'limit' => $limit,
            'truncated' => count($alerts) > $limit,
        ];
    }

    /**
     * The links the hourly check watches, as Setup › Check Links lists them,
     * and the redirector rules it switched off. A link's address is said as
     * its host: the rest can carry a network's key.
     *
     * @return array{data: list<array<string, mixed>>, checking: bool, days: int,
     *     rules_switched_off: list<array<string, mixed>>}
     */
    public function links(int $userId): array
    {
        $settings = $this->store->settings($userId);
        $store = new LinkWatchStore($this->conn);
        $links = [];
        foreach ($store->rows($userId) as ['link' => $link, 'state' => $state]) {
            $route = $state->routes === [] ? null : $state->routes[count($state->routes) - 1];
            $links[] = [
                'kind' => $link->kind,
                'id' => $link->id,
                'url_number' => $link->slot,
                'campaign_id' => $link->campaignId > 0 ? $link->campaignId : null,
                'name' => $link->label,
                'host' => LinkProbe::hostOf($link->url),
                'status' => $state->status,
                'detail' => $state->detail,
                'http_status' => $state->httpStatus,
                'down_since' => $state->downSince,
                'route' => $route['hosts'] ?? null,
                'carries_click_values' => $route['kept'] ?? null,
                'changed_at' => $state->changedAt,
                'change' => $state->changedAt === null ? null : $state->change,
                'checked_at' => $state->checkedAt,
                'opened_at' => $state->openedAt > 0 ? $state->openedAt : null,
            ];
        }
        $rules = [];
        foreach ($store->switchedOff($userId) as $ruleId => $rule) {
            $rules[] = [
                'rule_id' => $ruleId,
                'rule_name' => $rule['rule'],
                'rotator_id' => $rule['redirector_id'],
                'rotator_name' => $rule['redirector'],
                'switched_off_at' => $rule['since'],
            ];
        }

        return [
            'data' => $links,
            'checking' => $settings->enabled && $settings->checkLinks,
            'days' => WatchedLinks::DAYS,
            'rules_switched_off' => $rules,
        ];
    }

    /**
     * @param array<string, mixed> $alert a row of MysqlAlertStore::recent()
     * @return array<string, mixed>
     */
    private static function alert(array $alert, int $now): array
    {
        $kind = $alert['kind'];

        return [
            'alert_id' => $alert['alert_id'],
            'kind' => $alert['kind_key'],
            'title' => $kind === null ? 'Alert' : $kind->title(),
            'message' => $alert['message'],
            'campaign_id' => $alert['campaign_id'] > 0 ? $alert['campaign_id'] : null,
            'active' => AlertRun::isGoingOn($alert['last_seen_at'], $now),
            'first_seen_at' => $alert['first_seen_at'],
            'last_seen_at' => $alert['last_seen_at'],
            'page' => $kind?->page($alert['campaign_id']),
            'page_label' => $kind?->pageLabel(),
            'delivery' => self::DELIVERY[$alert['delivery']] ?? 'unknown',
            'sent_by' => $alert['sent_by'],
            'attempts' => $alert['attempts'],
            'delivery_note' => $alert['delivery_note'],
            'actions' => $alert['actions'],
            'dismissed' => $alert['dismissed_at'] !== null,
            'dismissed_at' => $alert['dismissed_at'],
        ];
    }

    /** @return array<string, mixed> */
    private static function shown(AlertSettings $settings): array
    {
        return array_replace($settings->toArray(), ['daily_cost_cap' => (float) $settings->dailyCostCap]);
    }

    /** A JSON value as the form's input spells it: a switch as '1' or '0', a number as text; else as given, refused. */
    private static function asInput(mixed $value, bool $switch): mixed
    {
        if ($switch) {
            $flag = RequestFlag::read($value);

            return $flag === null ? null : ($flag ? '1' : '0');
        }

        return is_int($value) || is_float($value) ? (string) $value : $value;
    }
}
