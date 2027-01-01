<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Controllers\StagedChangesController;
use Prosper202\Click\PublisherCredit;
use Prosper202\Rotator\RuleSplitTime;

/**
 * A staged change in the words a person approves it by: what it does, to
 * which record, and each field's value now and after. Pure: $current is what
 * StagedChangeRecord read.
 *
 * Every name and value here was written by an agent, a visitor or another
 * user: a page shows them as text and never as Prosper202's own words.
 */
final class StagedChangeReview
{
    private const ADDED = 'added';

    /**
     * Every write that can be staged => [what it does, to what, where the
     * record is read, how it is picked from a list, what its fields are
     * compared with]. {1}, {2} are the path's own segments. A read path of
     * null is a write that makes a new record. The last, when it is not the
     * record itself: ADDED for a write that adds something to it, or the
     * list of the record's that holds the row it changes, and that row's id.
     * StagedChangeReviewTest holds this to index.php's allowlist.
     *
     * @var array<string, array{0: string, 1: string, 2: ?string, 3?: ?array{0: string, 1: int}, 4?: array{0: string, 1: string, 2: int}|self::ADDED}>
     */
    private const ROUTES = [
        'POST /{r}' => ['Create', '{noun}', null],
        'PUT /{r}/{}' => ['Change', '{noun}', '/{r}/{1}'],
        'DELETE /{r}/{}' => ['Delete', '{noun}', '/{r}/{1}'],
        'POST /campaigns/setup' => ['Set up', 'campaign', null],
        'POST /campaigns/{}/clone' => ['Copy', 'campaign', '/campaigns/{1}', null, self::ADDED],
        'POST /ppc-networks/{}/variables' => ['Create', 'variable of a traffic source', null],
        'PUT /ppc-networks/{}/variables/{}' => ['Change', 'variable of a traffic source', '/ppc-networks/{1}/variables', ['ppc_variable_id', 2]],
        'DELETE /ppc-networks/{}/variables/{}' => ['Delete', 'variable of a traffic source', '/ppc-networks/{1}/variables', ['ppc_variable_id', 2]],
        'POST /ppc-accounts/{}/pixels' => ['Create', 'pixel of a traffic source account', null],
        'PUT /ppc-accounts/{}/pixels/{}' => ['Change', 'pixel of a traffic source account', '/ppc-accounts/{1}/pixels', ['pixel_id', 2]],
        'DELETE /ppc-accounts/{}/pixels/{}' => ['Delete', 'pixel of a traffic source account', '/ppc-accounts/{1}/pixels', ['pixel_id', 2]],
        'POST /conversions/uploads/{}/undo' => ['Undo', 'revenue upload', '/conversions/uploads', ['batch_id', 1]],
        'DELETE /reports/review-plans/{}' => ['Delete', 'review plan', '/reports/review-plans/{1}'],
        'POST /ltv/customers/{}/merge' => ['Merge another customer into', 'customer', '/ltv/customers/{1}'],
        'POST /ltv/companies/{}/merge' => ['Merge another company into', 'company', '/ltv/companies', ['company_id', 1]],
        'PUT /ltv/offer-pools' => ['Replace every offer pool and offer rule of', 'the account', '/ltv/offer-pools'],
        'POST /rotators/{}/rules' => ['Add a rule to', 'redirector', '/rotators/{1}', null, self::ADDED],
        'PUT /rotators/{}/rules' => ['Replace every rule of', 'redirector', '/rotators/{1}'],
        'PUT /rotators/{}/rules/{}' => ['Change', 'redirector rule', '/rotators/{1}/rules', ['id', 2]],
        'DELETE /rotators/{}/rules/{}' => ['Delete', 'redirector rule', '/rotators/{1}/rules', ['id', 2]],
        'POST /rotators/{}/rules/{}/split-test/winner' => ['Send everyone to the winner of', 'split test', '/rotators/{1}/rules/{2}/split-test'],
        'POST /landing-pages/{}/split-test/winner' => ['Send everyone to the winner of', 'split test', '/landing-pages/{1}/split-test'],
        'POST /attribution/models' => ['Create', 'attribution model', null],
        'PUT /attribution/models/{}' => ['Change', 'attribution model', '/attribution/models/{1}'],
        'DELETE /attribution/models/{}' => ['Delete', 'attribution model', '/attribution/models/{1}'],
        'POST /attribution/exports' => ['Create', 'attribution export', null],
        'POST /attribution/exports/{}/retry' => ['Run again', 'attribution export', '/attribution/exports/{1}'],
        'DELETE /attribution/exports/{}' => ['Delete', 'attribution export', '/attribution/exports/{1}'],
        'POST /apps/skan-encodings' => ['Create', 'SKAdNetwork encoding', null],
        'PUT /apps/skan-encodings/{}' => ['Change', 'SKAdNetwork encoding', '/apps/skan-encodings/{1}'],
        'DELETE /apps/skan-encodings/{}' => ['Delete', 'SKAdNetwork encoding', '/apps/skan-encodings/{1}'],
        'POST /apps/{}/app-token/rotate' => ['Replace the app token of', 'mobile app', '/apps/{1}'],
        'PUT /goals/{}/campaigns/{}' => ['Set a campaign\'s terms for', 'goal', '/goals/{1}', null, ['campaigns', 'campaign_id', 2]],
        'DELETE /goals/{}/campaigns/{}' => ['Take a campaign off', 'goal', '/goals/{1}'],
        'PUT /goals/{}/every-campaign' => ['Make every campaign count', 'goal', '/goals/{1}'],
        'DELETE /goals/{}/every-campaign' => ['Stop every campaign counting', 'goal', '/goals/{1}'],
        'POST /goals/{}/reevaluation' => ['Work out again', 'goal', '/goals/{1}'],
        'POST /events' => ['Record', 'event', null],
        'POST /destinations/{}/strategy' => ['Set the optimization strategy of', 'conversion destination', '/destinations/{1}'],
        'POST /ad-connections/{}/campaigns/{}/pause' => ['Pause', 'ChatGPT Ads campaign', '/ad-connections/{1}/campaigns/{2}'],
        'POST /ad-connections/{}/campaigns/{}/activate' => ['Turn on', 'ChatGPT Ads campaign', '/ad-connections/{1}/campaigns/{2}'],
        'POST /ad-connections/{}/campaigns/{}/template' => ['Set the tracking template of', 'ChatGPT Ads campaign', '/ad-connections/{1}/campaigns/{2}'],
        'POST /ad-connections/{}/campaigns/{}/event-settings' => ['Attach conversion events to', 'ChatGPT Ads campaign', '/ad-connections/{1}/campaigns/{2}'],
        'POST /ad-connections/{}/ad-groups/{}/pause' => ['Pause', 'ChatGPT Ads ad group', '/ad-connections/{1}/ad-groups/{2}'],
        'POST /ad-connections/{}/ad-groups/{}/activate' => ['Turn on', 'ChatGPT Ads ad group', '/ad-connections/{1}/ad-groups/{2}'],
        'POST /ad-connections/{}/ad-groups/{}/template' => ['Set the tracking template of', 'ChatGPT Ads ad group', '/ad-connections/{1}/ad-groups/{2}'],
        'POST /ad-connections/{}/ad-groups/{}/hints' => ['Replace the context hints of', 'ChatGPT Ads ad group', '/ad-connections/{1}/ad-groups/{2}'],
        'POST /ad-connections/{}/ad-groups/{}/target' => ['Set the Target CPA of', 'ChatGPT Ads ad group', '/ad-connections/{1}/ad-groups/{2}'],
        'POST /ad-connections/{}/campaigns/{}/ad-groups' => ['Create', 'ChatGPT Ads ad group', null],
        'POST /ad-connections/{}/ads/{}/pause' => ['Pause', 'ChatGPT Ads ad', '/ad-connections/{1}/ads/{2}'],
        'POST /ad-connections/{}/ads/{}/activate' => ['Turn on', 'ChatGPT Ads ad', '/ad-connections/{1}/ads/{2}'],
        'POST /ad-connections/{}/ads/{}/template' => ['Set the tracking template of', 'ChatGPT Ads ad', '/ad-connections/{1}/ads/{2}'],
        'POST /maxx/sites' => ['Create', 'Maxx site', null],
        'POST /maxx/sites/{}/rotate-ingest' => ['Replace the ingest key of', 'Maxx site', '/maxx/sites', ['site_key', 1]],
        'POST /maxx/sites/{}/revoke' => ['Revoke', 'Maxx site', '/maxx/sites', ['site_key', 1]],
        'POST /maxx/sites/{}/connect' => ['Connect this install to', 'Maxx site', '/maxx/sites', ['site_key', 1]],
        'POST /maxx/experiments' => ['Create', 'Maxx page test', null],
        'PATCH /maxx/experiments/{}' => ['Change', 'Maxx page test', '/maxx/experiments/{1}'],
        'PUT /maxx/experiments/{}/sections' => ['Set the sections of', 'Maxx page test', '/maxx/experiments/{1}'],
        'PUT /maxx/experiments/{}/goal' => ['Set the goal of', 'Maxx page test', '/maxx/experiments/{1}'],
        'POST /maxx/experiments/{}/publish' => ['Publish', 'Maxx page test', '/maxx/experiments/{1}'],
        'POST /maxx/experiments/{}/pause' => ['Pause', 'Maxx page test', '/maxx/experiments/{1}'],
        'POST /maxx/experiments/{}/archive' => ['Archive', 'Maxx page test', '/maxx/experiments/{1}'],
        'DELETE /maxx/experiments/{}' => ['Delete', 'Maxx page test', '/maxx/experiments/{1}'],
        'POST /extensions' => ['Install', 'extension', null],
        'POST /extensions/{}/upgrade' => ['Upgrade', 'extension', '/extensions/{1}'],
        'POST /extensions/{}/rollback' => ['Go back a version of', 'extension', '/extensions/{1}'],
        'POST /extensions/{}/deactivate' => ['Turn off', 'extension', '/extensions/{1}'],
        'DELETE /extensions/{}' => ['Uninstall', 'extension', '/extensions/{1}'],
        'POST /users/{}/roles' => ['Give a role to', 'user', '/users/{1}', null, self::ADDED],
        'DELETE /users/{}/roles/{}' => ['Take a role from', 'user', '/users/{1}'],
        'DELETE /users/{}/api-keys/{}' => ['Revoke an API key of', 'user', '/users/{1}'],
        'DELETE /users/{}/api-keys/by-ref/{}' => ['Revoke an API key of', 'user', '/users/{1}'],
        'POST /users/{}/identity-key/rotate' => ['Replace the identity key of', 'user', '/users/{1}'],
        'PUT /users/{}/preferences' => ['Change the preferences of', 'user', '/users/{1}/preferences'],
        'PUT /users/{}/alert-settings' => ['Change the alert settings of', 'user', '/users/{1}/alert-settings'],
        'PUT /users/{}/weekly-brief' => ['Change the weekly brief setting of', 'user', '/users/{1}/weekly-brief'],
        'PUT /users/{}/click-filter' => ['Change the click filter of', 'user', '/users/{1}/click-filter'],
        'POST /users/{}/click-filter/entries' => ['Add a click filter entry for', 'user', '/users/{1}', null, self::ADDED],
        'PUT /users/{}/click-filter/entries/{}' => ['Change', 'click filter entry', '/users/{1}/click-filter', ['entry_id', 2]],
        'DELETE /users/{}/click-filter/entries/{}' => ['Delete', 'click filter entry', '/users/{1}/click-filter', ['entry_id', 2]],
    ];

    /** The resources of the {r} routes, as a person names one. */
    private const NOUNS = [
        'campaigns' => 'campaign',
        'aff-networks' => 'campaign category',
        'ppc-networks' => 'traffic source',
        'ppc-accounts' => 'traffic source account',
        'trackers' => 'tracking link',
        'landing-pages' => 'landing page',
        'text-ads' => 'text ad',
        'forecast-events' => 'forecast event',
        'conversions' => 'conversion',
        'rotators' => 'redirector',
        'apps' => 'mobile app',
        'goals' => 'goal',
        'users' => 'user',
    ];

    /** Where a record's own name is, the first that holds one. */
    private const NAME_FIELDS = [
        'aff_campaign_name', 'landing_page_nickname', 'text_ad_name', 'ppc_account_name', 'ppc_network_name',
        'aff_network_name', 'rule_name', 'model_name', 'app_name', 'event_name', 'user_name', 'name', 'nickname',
        'title', 'label', 'address', 'file_name', 'primary_ref', 'email',
    ];

    /** The path's own ids that name another record than the one in the title. */
    private const PATH_FIELDS = [
        'ppc-networks' => 'ppc_network_id',
        'ppc-accounts' => 'ppc_account_id',
        'rotators' => 'rotator_id',
        'users' => 'user_id',
        'campaigns' => 'campaign_id',
        'roles' => 'role_id',
    ];

    /** The same of an extension: its health and log move by themselves. */
    private const EXTENSION_FIELDS = [
        'id', 'name', 'publisher', 'version', 'status', 'signed', 'publisher_key_fingerprint', 'granted', 'events_sent', 'rollback_to', 'manifest',
    ];

    /** Counts that move with traffic: no part of what an approval is of. */
    private const LIVE_COUNTS = ['live_outcomes', 'waiting'];

    /** The same, of what a delete takes: an approval is of there being some, or none. */
    private const LIVE_CASCADES = ['attribution-credits'];

    /**
     * What an approval of a Maxx write is compared by, with the fields it
     * sends. Maxx decides what its answers hold, live figures included; its
     * `version` moves with every edit of a test.
     */
    private const MAXX_FIELDS = ['key', 'site_key', 'name', 'status', 'version'];

    /** A field holding the id of another record => where that record is read. */
    private const REFERENCES = [
        'aff_campaign_id' => ['/campaigns/', 'Campaign'],
        'aff_network_id' => ['/aff-networks/', 'Category'],
        'ppc_network_id' => ['/ppc-networks/', 'Traffic source'],
        'ppc_account_id' => ['/ppc-accounts/', 'Traffic source account'],
        'landing_page_id' => ['/landing-pages/', 'Landing page'],
        'text_ad_id' => ['/text-ads/', 'Text ad'],
        'rotator_id' => ['/rotators/', 'Redirector'],
        'campaign_id' => ['/campaigns/', 'Campaign'],
        'user_id' => ['/users/', 'User'],
        'role_id' => ['/users/roles#', 'Role'],
        'default_campaign' => ['/campaigns/', 'Default campaign'],
        'default_lp' => ['/landing-pages/', 'Default landing page'],
    ];

    /** A tracking link's costs: a value for one, 0 included, clears the other (TrackersController::beforeUpdate()). */
    private const LINK_COSTS = ['click_cpc', 'click_cpa'];

    /**
     * A redirector's default: naming another one clears every other part and
     * the auto-monetizer; one that restates it, or names none where there is
     * none, writes nothing (RotatorsController::plannedDefault()).
     */
    private const DEFAULTS = ['default_url', 'default_campaign', 'default_lp'];

    private const LABELS = [
        'source_customer_id' => 'Customer merged in',
        'source_company_id' => 'Company merged in',
        // A campaign setup's parts.
        'aff_network' => 'Category',
        'ppc_network' => 'Traffic source',
        'ppc_account' => 'Traffic source account',
        'tracker' => 'Tracking link',
        'aff_campaign_payout' => 'Payout',
        'aff_campaign_cpc' => 'Cost per click',
        'aff_campaign_rotate' => 'Rotate the URLs',
        'landing_page_nickname' => 'Name',
        'click_cpc' => 'Cost per click',
        'click_cpa' => 'Cost per action',
        'click_cloaking' => 'Cloaking',
        'query_string_template' => 'Tracking template',
        'conversion_event_setting_ids' => 'Conversion events',
        'optimize' => 'Optimization strategy',
        'user_fname' => 'First name',
        'user_lname' => 'Last name',
        'url' => 'URL',
    ];

    private const FIELD_PREFIXES = [
        'aff_campaign_', 'aff_network_', 'ppc_account_', 'ppc_network_', 'landing_page_', 'text_ad_', 'user_pref_', 'user_',
    ];

    private const ACRONYMS = ['url' => 'URL', 'id' => 'ID', 'cpc' => 'CPC', 'cpa' => 'CPA', 'ip' => 'IP', 'api' => 'API'];

    /**
     * What the write does and to what; null for one this table does not know.
     *
     * @return array{action: string, noun: string, read: ?string, pick: ?array{0: string, 1: string}, creates: bool, among: ?array{0: string, 1: string, 2: string}, adds: bool}|null
     */
    public static function describe(string $method, string $path): ?array
    {
        $method = strtoupper($method);
        foreach (self::ROUTES as $route => $words) {
            [$routeMethod, $pattern] = explode(' ', $route, 2);
            if ($routeMethod !== $method
                && !(in_array($routeMethod, ['PUT', 'PATCH'], true) && in_array($method, ['PUT', 'PATCH'], true))) {
                continue;
            }
            $regex = '#^' . str_replace(['{r}', '{}'], ['(?<r>' . implode('|', array_keys(self::NOUNS)) . ')', '([^/]+)'], $pattern) . '$#D';
            if (preg_match($regex, $path, $m) !== 1) {
                continue;
            }
            $resource = $m['r'] ?? '';
            unset($m['r']);
            $segments = array_values($m);
            if ($resource !== '') {
                array_splice($segments, 1, 1);
            }
            $fill = static fn (string $text): string => str_replace(
                ['{r}', '{1}', '{2}'],
                [$resource, $segments[1] ?? '', $segments[2] ?? ''],
                $text
            );

            return [
                'action' => $words[0],
                'noun' => $resource === '' ? $words[1] : self::NOUNS[$resource],
                'read' => $words[2] === null ? null : $fill($words[2]),
                'pick' => isset($words[3]) ? [$words[3][0], $segments[$words[3][1]]] : null,
                'creates' => $words[2] === null,
                'among' => is_array($words[4] ?? null) ? [$words[4][0], $words[4][1], $segments[$words[4][2]]] : null,
                'adds' => ($words[4] ?? null) === self::ADDED,
            ];
        }

        return null;
    }

    /**
     * What the approval carries: a digest of the write and of the record it
     * was shown against, so an approval of something else is refused.
     *
     * @param array<string, mixed> $change the stored change
     * @param array{state: string, record: mixed, note: ?string, changes: array<string, mixed>, also: mixed, planned?: ?array<string, mixed>, refused?: ?string} $current
     */
    public static function digest(array $change, array $current): string
    {
        if (is_array($current['record'])) {
            $path = (string) ($change['path'] ?? '');
            $current['record'] = match (true) {
                str_starts_with($path, '/maxx/') => array_intersect_key($current['record'], array_flip(self::MAXX_FIELDS) + (is_array($change['payload'] ?? null) ? $change['payload'] : [])),
                str_starts_with($path, '/extensions/') => array_intersect_key($current['record'], array_flip(self::EXTENSION_FIELDS)),
                // Its catalog moves with every campaign and product; its revision is what a save is held to.
                $path === '/ltv/offer-pools' => array_diff_key($current['record'], ['catalog' => true]),
                default => array_diff_key($current['record'], array_flip(self::LIVE_COUNTS)),
            };
        }
        foreach (is_array($current['also']['cascade'] ?? null) ? $current['also']['cascade'] : [] as $i => $entry) {
            if (is_array($entry) && isset($entry['count']) && in_array($entry['resource'] ?? null, self::LIVE_CASCADES, true)) {
                $current['also']['cascade'][$i]['count'] = $entry['count'] > 0;
            }
        }
        $json = json_encode(
            [
                'v' => 2,
                'change' => [$change['change_id'] ?? null, $change['method'] ?? null, $change['path'] ?? null, self::sorted($change['payload'] ?? null)],
                'current' => [$current['state'], self::sorted($current['record']), self::sorted($current['changes']), self::sorted($current['also']), self::sorted($current['planned'] ?? null)],
            ],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION
        );

        return hash('sha256', $json);
    }

    private static function sorted(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }

    /**
     * @param array<string, mixed> $change the stored change
     * @param array{state: string, record: mixed, note: ?string, changes: array<string, mixed>, also: mixed, planned?: ?array<string, mixed>, refused?: ?string} $current
     *        StagedChangeRecord::read()
     * @param callable(string): ?string $nameAt the name of the record at an API path, null when it cannot be told
     * @return array<string, mixed>
     */
    public static function build(array $change, array $current, callable $nameAt): array
    {
        $method = strtoupper((string) ($change['method'] ?? ''));
        $path = (string) ($change['path'] ?? '');
        $words = self::describe($method, $path);
        $payload = is_array($change['payload'] ?? null) ? StagedChangesController::redactSecrets($change['payload']) : [];
        $record = is_array($current['record']) ? StagedChangesController::redactSecrets($current['record']) : null;
        $creates = $words !== null && $words['creates'];

        $planned = is_array($current['planned'] ?? null) ? StagedChangesController::redactSecrets($current['planned']) : [];

        $changes = [];
        foreach ($current['changes'] as $field => $step) {
            $changes[] = self::row((string) $field, $step['from'] ?? null, $step['to'] ?? null, true, $nameAt);
        }
        if ($changes === []) {
            [$now, $complete] = self::comparedWith($words, $record);
            $cleared = $record === null ? [] : self::cleared($method, $path, $payload, $record);
            foreach ($payload + $cleared + $planned as $field => $new) {
                $field = (string) $field;
                $sent = array_key_exists($field, $payload);
                $known = array_key_exists($field, $now);
                if (!$sent && (self::same($field, $known ? $now[$field] : null, $new) || (!$known && in_array($new, [null, '', 0, 0.0, []], true)))) {
                    continue;
                }
                $kept = !$sent || !array_key_exists($field, $planned) || self::same($field, $new, $planned[$field]);
                $row = self::row($field, $known ? $now[$field] : null, $kept ? $new : $planned[$field], $known || $complete, $nameAt);
                $changes[] = ['sent' => $sent, 'requested' => $kept ? null : self::text($field, $new, $nameAt)] + $row;
            }
        }

        $refused = $current['refused'] ?? null;
        if ($method === 'POST' && $path === '/users') {
            $refused = 'A new user needs a password, and a proposal may not carry one.';
        }
        $said = $refused === null ? self::consequences($method, $path, $planned + $payload, $record, array_column($changes, 'field')) : [];
        if (is_string($current['note'])) {
            array_unshift($said, $current['note']);
        }

        $removed = [];
        if ($method === 'DELETE' && $record !== null) {
            foreach ($record as $field => $value) {
                if ($value !== null && $value !== '' && $value !== []) {
                    $removed[] = ['field' => (string) $field, 'label' => self::label((string) $field), 'value' => self::text((string) $field, $value, $nameAt)];
                }
            }
        }

        $titled = $words['read'] ?? null;
        if ($method === 'DELETE' && $titled !== null && $words['pick'] === null && $titled !== $path) {
            // A part taken off a record: the preview's record is the part.
            $name = $nameAt($titled);
        } else {
            $name = $record === null ? ($creates ? self::nameOf($payload) ?? self::nameOf($planned) : null) : self::nameOf($record);
        }

        return [
            'action' => $words['action'] ?? $method,
            'noun' => $words['noun'] ?? $path,
            'record_name' => $name,
            'about' => self::about($path, $name === null ? null : $titled, $nameAt),
            'record_state' => $current['state'],
            'note' => $said === [] ? null : implode(' ', $said),
            'refused' => $refused,
            'changes' => $changes,
            'removed' => $removed,
            'also' => self::also($current['also']),
        ];
    }

    /**
     * What the write empties without being sent it, as null.
     *
     * @param array<array-key, mixed> $payload
     * @param array<array-key, mixed> $record
     * @return array<string, null>
     */
    private static function cleared(string $method, string $path, array $payload, array $record): array
    {
        if (!in_array($method, ['PUT', 'PATCH'], true) || preg_match('#^/(trackers|rotators)/[^/]+$#D', $path, $m) !== 1) {
            return [];
        }
        if ($m[1] === 'trackers') {
            $sent = array_filter(array_intersect_key($payload, array_flip(self::LINK_COSTS)), static fn (mixed $cost): bool => $cost !== null);

            return $sent === [] ? [] : array_fill_keys(array_filter(self::LINK_COSTS, static fn (string $field): bool => isset($record[$field])), null);
        }
        $held = static fn (mixed $value): mixed => in_array($value, [null, '', 0, '0'], true) ? null : $value;
        foreach (array_intersect_key($payload, array_flip(self::DEFAULTS)) as $field => $value) {
            if (!PayloadKeys::same($held($value), $held($record[$field] ?? null))) {
                return array_fill_keys(array_filter(
                    [...self::DEFAULTS, 'auto_monetizer'],
                    static fn (string $part): bool => $held($record[$part] ?? null) !== null
                ), null);
            }
        }

        return [];
    }

    /**
     * What the write does besides the values shown, in plain words: to other
     * records, to people signed in, to what is sent out. $after holds the
     * fields as they would be stored, $shown those the review shows.
     *
     * @param array<array-key, mixed> $after
     * @param ?array<array-key, mixed> $record
     * @param list<string> $shown
     * @return list<string>
     */
    private static function consequences(string $method, string $path, array $after, ?array $record, array $shown): array
    {
        $method = $method === 'PATCH' ? 'PUT' : $method;
        $route = $method . ' ' . preg_replace('#/[0-9]+(?=/|$)#', '/{}', $path);
        $moves = static fn (string $field): bool => array_key_exists($field, $after)
            && self::known($after[$field]) !== self::known($record[$field] ?? null);
        $said = [];
        switch ($route) {
            case 'PUT /campaigns/{}':
                if ($moves('aff_network_id')) {
                    $said[] = 'Reports count its past clicks under the new category too.';
                }
                if (array_filter(RuleSplitTime::ADDRESS[RuleSplitTime::CAMPAIGN], $moves) !== []) {
                    $said[] = 'Split tests of redirector rules that send visitors to this campaign start over when that changes where they go.';
                }
                break;
            case 'PUT /landing-pages/{}':
                if (array_filter(RuleSplitTime::ADDRESS[RuleSplitTime::PAGE], $moves) !== []) {
                    $said[] = 'Split tests of redirector rules that send visitors to this page start over.';
                }
                break;
            case 'PUT /rotators/{}/rules':
            case 'PUT /rotators/{}/rules/{}':
                if (array_intersect(['rules', 'status', 'criteria', 'redirects'], $shown) !== []) {
                    $said[] = 'A rule whose criteria, destinations or weights change, or that is turned on or off, starts its split test over.';
                }
                break;
            case 'PUT /ppc-accounts/{}':
                if ($moves('ppc_network_id')) {
                    $said[] = 'Reports count its past clicks under the new traffic source too.';
                }
                break;
            case 'PUT /trackers/{}':
                if ($moves('tracker_id_public')) {
                    $said[] = 'Links already in use carry the public ID it has now, and stop leading here.';
                }
                break;
            case 'POST /conversions':
                if (($after['status'] ?? null) === 'reversed') {
                    $said[] = 'The sale named is taken back: the click\'s payout, the reports and the customer\'s value change with it, and the traffic source is told where a correction URL is set, as is each destination that has the sale and takes corrections.';
                    break;
                }
                if (!array_key_exists('payout', $after)) {
                    $said[] = 'No payout is sent, so the sale is worth the click\'s payout then, or the campaign\'s where every sale adds to the click.';
                }
                $said[] = 'The sale is added to its click and to the reports, to the customer\'s value when a customer is named, and it goes to the traffic source\'s postback where one is set and to the destinations that are on.';
                break;
            case 'POST /conversions/uploads/{}/undo':
                $said[] = 'Each click is worth again what it was before the upload, and the reports and customer values change with it.';
                break;
            case 'POST /ltv/customers/{}/merge':
                $said[] = 'Everything the customer merged in has (sales, subscriptions, aliases, conversions, clicks) moves to this one, which keeps its own value where both fill in a custom field. The customer merged in then leaves every report. There is no way to split them again.';
                break;
            case 'POST /ltv/companies/{}/merge':
                $said[] = 'The customers of the company merged in move to this one, and that company is deleted. There is no way to split them again.';
                break;
            case 'DELETE /conversions/{}':
                $said[] = 'A destination that holds the sale and takes corrections is told.';
                break;
            case 'POST /events':
                $said[] = 'Goals the events reach are counted: each can record a conversion on the click, which goes to the traffic source\'s postback and to the destinations that are on.';
                break;
            case 'POST /goals/{}/reevaluation':
                $said[] = 'Outcomes already counted are worked out again, up to the limit named (100 when none is): conversions can be added, replaced or taken back, the clicks\' payouts change with them, and postbacks and destinations can be told.';
                break;
            case 'PUT /goals/{}':
                $said[] = 'The new definition counts from the moment it is approved; what was already counted stays as it is.';
                break;
            case 'PUT /goals/{}/every-campaign':
                $said[] = 'It counts on every campaign from the moment this is approved, those made later included.';
                break;
            case 'POST /attribution/models':
            case 'PUT /attribution/models/{}':
                if (self::known($after['is_default'] ?? null) === '1' && $moves('is_default')) {
                    $said[] = 'The model that is the default now stops being it, and reports that name no model use this one.';
                }
                if ($method === 'PUT' && ($moves('model_type') || $moves('lookback_days') || $moves('status') || $moves('weighting_config'))) {
                    $said[] = 'While it is active, credit it has given is worked out again.';
                }
                break;
            case 'POST /attribution/exports':
                if (!isset($after['model_id'])) {
                    $said[] = 'It uses the model that is the default when this is approved.';
                }
                $said[] = 'The period is counted from the moment this is approved, and the cron job then makes the file.';
                break;
            case 'POST /apps':
                $said[] = ($after['platform'] ?? null) === 'android'
                    ? 'The app also gets a goal that counts its installs.'
                    : 'App Store postbacks already received for this app are given to it.';
                break;
            case 'PUT /apps/{}':
                $said[] = ($record['platform'] ?? null) === 'android'
                    ? 'Test installs already received are judged again: they count, or stop counting, as Accept test signals says.'
                    : 'App Store postbacks already received for this app and not yet given to one are given to it, and test postbacks count, or stop counting, as Accept test signals says.';
                break;
            case 'POST /apps/{}/app-token/rotate':
                $said[] = 'The token in use now stops working at once: builds that carry it are refused until they are given the new one.';
                break;
            case 'POST /users/{}/identity-key/rotate':
                $said[] = 'The key in use now stops working at once: customer signatures made with it no longer link a click to a customer.';
                break;
            case 'PUT /users/{}':
                if ($moves('user_active')) {
                    $said[] = self::known($after['user_active']) === '1'
                        ? 'The user can sign in again, and the API keys the account holds work again.'
                        : 'The user is signed out everywhere, and the API keys the account holds stop working.';
                }
                break;
            case 'POST /users/{}/roles':
                if (self::known($after['role_id'] ?? null) === (string) PublisherCredit::PUBLISHER_ROLE_ID) {
                    $said[] = 'Clicks on the approver\'s own links that carry this user\'s publisher ID can then be credited to the user.';
                }
                break;
            case 'PUT /users/{}/weekly-brief':
                if ($moves('enabled') && self::known($after['enabled']) === '1') {
                    $said[] = 'The brief is then sent every week, the first one on the next Monday morning in the user\'s time zone, to the channels their alert settings turn on.';
                }
                break;
            case 'PUT /users/{}/preferences':
                if ($moves('user_account_currency')) {
                    $said[] = 'Every campaign\'s payout is also converted to the new currency, at the exchange rate when this is approved, and the order values and customer costs saved for Target Bids are cleared.';
                }
                if ($moves('cb_key')) {
                    $said[] = 'ClickBank has to be verified again.';
                }
                break;
            default:
                if (preg_match('#^POST /maxx/sites/[^/]+/(rotate-ingest|revoke)$#D', $route) === 1) {
                    $said[] = 'The ingest key in use now stops working at once.';
                } elseif ($route === 'POST /extensions') {
                    $said[] = 'It is installed and left off: turning it on, which makes its API key, is done on Account › Extensions.';
                } elseif (preg_match('#^POST /extensions/[^/]+/(upgrade|rollback|deactivate)$#D', $route, $m) === 1) {
                    $said[] = $m[1] === 'deactivate'
                        ? 'Its API key and signing secret stop working at once, and it is sent nothing more.'
                        : 'Its service is first asked to move its own records to that version, where its manifest says it does. If it is on, it stays on, with the permissions shown.';
                }
        }
        $service = str_starts_with($path, '/maxx/') ? 'Maxx' : (str_starts_with($path, '/ad-connections/') ? 'ChatGPT Ads' : null);
        if ($service !== null && $method !== 'DELETE' && $after !== []) {
            $said[] = 'The values are shown as sent: ' . $service . ' decides what it stores.';
        }

        return $said;
    }

    /** A value as one text for each way it is written: 1, "1" and true are one, null and "" are another. */
    private static function known(mixed $value): string
    {
        return is_array($value) || $value instanceof \stdClass
            ? json_encode(self::sorted($value), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)
            : (string) (is_bool($value) ? (int) $value : $value);
    }

    /**
     * The values the payload's are set beside, and whether a field missing
     * from them is one the record does not have rather than one not shown.
     *
     * @param ?array<string, mixed> $words describe()
     * @param ?array<array-key, mixed> $record
     * @return array{0: array<array-key, mixed>, 1: bool}
     */
    private static function comparedWith(?array $words, ?array $record): array
    {
        if ($words === null || $words['creates'] || $words['adds']) {
            return [[], $words !== null];
        }
        if ($record === null || $words['among'] === null) {
            return [$record ?? [], false];
        }
        [$list, $key, $id] = $words['among'];
        foreach (is_array($record[$list] ?? null) ? $record[$list] : [] as $row) {
            if (is_array($row) && (string) ($row[$key] ?? '') === $id) {
                return [$row, true];
            }
        }

        return [[], true];
    }

    /**
     * The other records the path names: the redirector a rule is of, the
     * role a user is given. $named is the read path of the record the title
     * names already.
     *
     * @param callable(string): ?string $nameAt
     * @return list<array{field: string, label: string, value: string}>
     */
    private static function about(string $path, ?string $named, callable $nameAt): array
    {
        $segments = explode('/', ltrim($path, '/'));
        if (count($segments) < 3 || in_array($segments[0], ['ad-connections', 'maxx', 'attribution'], true)) {
            return [];
        }
        $rows = [];
        foreach (array_chunk($segments, 2) as $pair) {
            $field = self::PATH_FIELDS[$pair[0]] ?? null;
            if ($field === null || !isset($pair[1]) || $named === '/' . $pair[0] . '/' . $pair[1]) {
                continue;
            }
            $rows[] = ['field' => $field, 'label' => self::label($field), 'value' => (string) self::text($field, $pair[1], $nameAt)];
        }

        return $rows;
    }

    /** @param array<array-key, mixed> $record */
    public static function nameOf(array $record): ?string
    {
        foreach (self::NAME_FIELDS as $field) {
            if (isset($record[$field]) && is_string($record[$field]) && trim($record[$field]) !== '') {
                return $record[$field];
            }
        }
        $definition = $record['definition'] ?? $record['manifest'] ?? null;

        return is_array($definition) ? self::nameOf($definition) : null;
    }

    /**
     * @param callable(string): ?string $nameAt
     * @return array{sent: bool, requested: ?string, field: string, label: string, old: ?string, new: ?string, old_known: bool, same: bool}
     */
    private static function row(string $field, mixed $old, mixed $new, bool $oldKnown, callable $nameAt): array
    {
        return [
            'sent' => true,
            'requested' => null,
            'field' => $field,
            'label' => self::label($field),
            'old' => $oldKnown ? self::text($field, $old, $nameAt) : null,
            'new' => self::text($field, $new, $nameAt),
            'old_known' => $oldKnown,
            'same' => $oldKnown && self::same($field, $old, $new),
        ];
    }

    public static function label(string $field): string
    {
        if (isset(self::REFERENCES[$field])) {
            return self::REFERENCES[$field][1];
        }
        if (isset(self::LABELS[$field])) {
            return self::LABELS[$field];
        }
        $rest = $field;
        foreach (self::FIELD_PREFIXES as $prefix) {
            if (str_starts_with($field, $prefix) && strlen($field) > strlen($prefix)) {
                $rest = substr($field, strlen($prefix));
                break;
            }
        }
        $words = array_map(
            static fn (string $word): string => self::ACRONYMS[$word] ?? $word,
            array_values(array_filter(explode('_', $rest), static fn (string $word): bool => $word !== ''))
        );

        return $words === [] ? $field : ucfirst(implode(' ', $words));
    }

    /**
     * A value as text, whole: an approval of a value shown cut short would
     * be of something the person did not see. null is no value.
     *
     * @param callable(string): ?string $nameAt
     */
    private static function text(string $field, mixed $value, callable $nameAt): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_scalar($value)) {
            $text = (string) $value;
            if (isset(self::REFERENCES[$field]) && preg_match('/^[1-9][0-9]{0,17}$/D', $text) === 1) {
                $name = $nameAt(self::REFERENCES[$field][0] . $text);

                return $name === null ? $text : $name . ' (#' . $text . ')';
            }

            return $text;
        }

        return json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    }

    private static function same(string $field, mixed $old, mixed $new): bool
    {
        if (is_bool($old)) {
            $old = (int) $old;
        }
        if (is_bool($new)) {
            $new = (int) $new;
        }
        if (is_scalar($old) && is_scalar($new)) {
            // Money is read as 9.50000 and sent as 9.5; a name of digits is text.
            $number = '/^-?(0|[1-9][0-9]{0,14})(\.[0-9]{1,6})?$/D';
            if (!in_array($field, self::NAME_FIELDS, true) && preg_match($number, (string) $old) === 1 && preg_match($number, (string) $new) === 1) {
                return abs((float) $old - (float) $new) < 0.0000001;
            }

            return (string) $old === (string) $new;
        }

        return self::sorted($old) === self::sorted($new);
    }

    /**
     * What else a delete takes with it, and what would be left pointing at
     * the record. A preview that names an action and counts nothing has a
     * count of null; the kinds of record one action is for are one row.
     *
     * @return list<array{what: string, count: ?int, effect: string, names: list<string>}>
     */
    private static function also(mixed $also): array
    {
        $rows = [];
        $actions = [];
        foreach (is_array($also['cascade'] ?? null) ? $also['cascade'] : [] as $entry) {
            if (is_array($entry) && is_string($entry['action'] ?? null) && !array_key_exists('count', $entry)) {
                $actions[$entry['action']][] = str_replace(['-', '_'], ' ', (string) preg_replace('/^202_/', '', (string) ($entry['resource'] ?? 'records')));
                continue;
            }
            if (is_array($entry) && (int) ($entry['count'] ?? 0) > 0) {
                $rows[] = [
                    'what' => str_replace(['-', '_'], ' ', (string) ($entry['resource'] ?? 'records')),
                    'count' => (int) $entry['count'],
                    'effect' => is_string($entry['effect'] ?? null) ? $entry['effect'] : 'removed',
                    'names' => [],
                ];
            }
        }
        foreach ($actions as $action => $kinds) {
            $kinds = array_values(array_unique($kinds));
            $rows[] = [
                'what' => count($kinds) === 1 ? $kinds[0] : 'records of ' . count($kinds) . ' kinds',
                'count' => null,
                'effect' => $action === 'delete' ? 'removed' : (string) $action,
                'names' => count($kinds) === 1 ? [] : $kinds,
            ];
        }
        foreach (is_array($also['left_out'] ?? null) ? $also['left_out'] : [] as $what => $names) {
            if ($names !== []) {
                $rows[] = ['what' => (string) $what, 'count' => count($names), 'effect' => 'removed', 'names' => array_values($names)];
            }
        }
        foreach (is_array($also['in_use_by'] ?? null) ? $also['in_use_by'] : [] as $kind => $uses) {
            if (is_array($uses) && (int) ($uses['count'] ?? 0) > 0) {
                $rows[] = [
                    'what' => str_replace(['-', '_'], ' ', (string) $kind),
                    'count' => (int) $uses['count'],
                    'effect' => 'left_pointing',
                    'names' => array_values(array_filter(
                        array_map(static fn (mixed $r): mixed => is_array($r) ? ($r['name'] ?? null) : null, $uses['records'] ?? []),
                        'is_string'
                    )),
                ];
            }
        }

        return $rows;
    }
}
