<?php

declare(strict_types=1);

namespace Prosper202\AdPlatforms\OpenAiAds;

use Prosper202\AdPlatforms\AdConnectionInputException;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\AdPlatforms\AdPlatformUnavailable;
use Prosper202\Setup\ChatGptAdsSource;

/**
 * A ChatGPT Ads connection's campaigns, ad groups and ads, read from and
 * changed at OpenAI with the connection's Advertiser API key: status, review
 * status, budget and serving issues; pause and activate at each level; the
 * tracking template (landing_page_configuration.query_string_template); the
 * conversion event settings a campaign counts; and spend by campaign.
 *
 * Every write can be previewed ($dryRun): the object is read and what would
 * change is answered, and nothing is sent. Attaching event settings is a
 * read, a merge and a write, because OpenAI's conversion_event_setting_ids
 * replaces the list: a setting someone else attached between the read and
 * the write is lost, which the answer cannot know.
 *
 * OpenAI not reached, its rate limit and an answer that is not what its API
 * documents throw AdPlatformUnavailable: nothing the caller sent is wrong. A
 * refused key is an AdConnectionInputException naming api_key; an object the
 * ad account does not have, one naming id with $platform NOT_FOUND; OpenAI
 * refusing the request itself (a 400 or 409), $platform REFUSED.
 *
 * A write is done only when OpenAI's answer, or a read of the object after
 * it, shows the change on the object asked for. A write whose answer could be
 * a landed write (no answer, a 5xx, a 2xx that does not show the change) is
 * never answered as failed-try-again: the object is read back, and when that
 * does not settle it the answer is UNCONFIRMED, saying it may have been
 * applied (CLAUDE.md #13).
 *
 * An ad group's context hints (replaced as a whole, refused when the list at
 * OpenAI is not the one the change was made against), its target cost per
 * conversion, and a new ad group for one theme, its bidding copied from an
 * ad group of the same campaign and the theme's key in its tracking
 * template (THEME_PARAM).
 *
 * Not here: creating campaigns, ads or creatives, budgets, audiences, feeds,
 * bulk jobs.
 */
final class OpenAiAdsCampaigns
{
    /** Levels as the API path names them => OpenAI's path. */
    public const LEVELS = ['campaigns' => 'campaigns', 'ad-groups' => 'ad_groups', 'ads' => 'ads'];
    public const PAGE_LIMIT = 100;
    public const MAX_PAGE_LIMIT = 500;
    public const SPEND_MAX_DAYS = 365;
    private const SPEND_PAGE = 2000;
    private const SPEND_MAX_PAGES = 5;
    private const OBJECT_ID = '/\A[a-z]+_[A-Za-z0-9-]{1,64}\z/D';
    /** OpenAI's limit on an ad group's context_hints. */
    public const MAX_HINTS = 2000;
    /** Prosper202's own bound on one hint: OpenAI documents none. */
    public const MAX_HINT_CHARS = 500;
    /** The tracking template parameter that names an ad group's theme on the landing page. */
    public const THEME_PARAM = 'p202_theme';
    public const THEME = '/\A[a-z0-9_-]{1,40}\z/D';
    /** The largest target accepted, in account-currency major units (OpenAI's max_bid_micros bound is far above it). */
    public const MAX_TARGET = '1000000';
    /** The kind an AdConnectionInputException carries when OpenAI's object changed since the change was made. */
    public const STALE = 'stale';
    private const CAMPAIGN_GROUP_PAGES = 5;

    public function __construct(private readonly AdConnectionStore $store, private readonly AdvertiserApi $api)
    {
    }

    /**
     * One page of a level, newest first as OpenAI orders it, with serving issues. $parentId narrows ad groups to a
     * campaign and ads to an ad group. Null when the account has no such connection.
     *
     * @return array{data: list<array<string, mixed>>, has_more: bool, after: ?string}|null
     */
    public function list(int $userId, int $connectionId, string $level, ?string $parentId, int $limit, ?string $after): ?array
    {
        $path = self::path($level);
        $key = $this->key($userId, $connectionId);
        if ($key === null) {
            return null;
        }
        $query = ['include' => ['serving_issues'], 'limit' => $limit];
        if ($parentId !== null) {
            $query[$level === 'ad-groups' ? 'campaign_id' : 'ad_group_id'] = self::objectId($parentId, $level === 'ad-groups' ? 'campaign_id' : 'ad_group_id');
        }
        if ($after !== null) {
            $query['after'] = self::cursor($after);
        }
        $answer = $this->called($this->api->get($key, $path, $query), 'list the ' . str_replace('-', ' ', $level));
        $rows = $answer['data'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'OpenAI\'s answer has no list of ' . str_replace('-', ' ', $level) . '.');
        }
        $last = $answer['last_id'] ?? null;
        $more = ($answer['has_more'] ?? false) === true;

        return [
            'data' => array_map(fn (mixed $row): array => self::shape($level, is_array($row) ? $row : []), $rows),
            'has_more' => $more,
            'after' => $more && is_string($last) && $last !== '' ? $last : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function get(int $userId, int $connectionId, string $level, string $objectId): ?array
    {
        $key = $this->key($userId, $connectionId);
        if ($key === null) {
            return null;
        }

        return self::shape($level, $this->read($key, $level, $objectId));
    }

    /**
     * Pause or activate a campaign, ad group or ad. Null when the account has no such connection.
     *
     * @return array<string, mixed>|null
     */
    public function setStatus(int $userId, int $connectionId, string $level, string $objectId, string $action, bool $dryRun): ?array
    {
        if ($action !== 'pause' && $action !== 'activate') {
            throw new \LogicException('action is pause or activate');
        }
        $key = $this->key($userId, $connectionId);
        if ($key === null) {
            return null;
        }
        $objectId = self::objectId($objectId, 'id');
        $to = $action === 'pause' ? 'paused' : 'active';
        // Read first: the preview, what was there before, and what cannot be changed.
        $current = self::shape($level, $this->read($key, $level, $objectId));
        if ($current['status'] === 'archived') {
            throw new AdConnectionInputException('id', $objectId . ' is archived at OpenAI: an archived object is neither paused nor activated, and nothing was sent.');
        }
        $ended = $level === 'campaigns' && is_int($current['end_time'] ?? null) && $current['end_time'] <= time();
        if ($action === 'activate' && $ended) {
            throw new AdConnectionInputException('id', $objectId . '\'s end time has passed at OpenAI, so it would not serve: change its schedule in ChatGPT Ads Manager first. Nothing was sent.');
        }
        $change = ['status' => ['from' => $current['status'], 'to' => $to]];
        if ($dryRun) {
            return self::preview($action, $level, $current, $change) + ($current['status'] === $to ? ['unchanged' => true] : []);
        }
        if ($current['status'] === $to) {
            return ['dry_run' => false, 'unchanged' => true, 'action' => $action, 'level' => $level, 'record' => $current, 'previous' => ['status' => $current['status']]];
        }
        $done = $this->written(
            $this->api->post($key, self::path($level) . '/' . $objectId . '/' . $action, []),
            $key,
            $level,
            $objectId,
            $action . ' ' . $objectId,
            static fn (array $record): bool => $record['status'] === $to
        );

        return ['action' => $action, 'level' => $level, 'record' => $done, 'previous' => ['status' => $current['status']]];
    }

    /**
     * Set the tracking template OpenAI appends to the ad's destination URL, on a campaign, an ad group or an ad
     * (the lowest level set wins). Null when the account has no such connection.
     *
     * @return array<string, mixed>|null
     */
    public function setTemplate(int $userId, int $connectionId, string $level, string $objectId, ?string $template, bool $dryRun): ?array
    {
        $template = self::template($template ?? TrackingTemplate::default());
        $key = $this->key($userId, $connectionId);
        if ($key === null) {
            return null;
        }
        $objectId = self::objectId($objectId, 'id');
        $current = self::shape($level, $this->read($key, $level, $objectId));
        $previous = ['query_string_template' => $current['query_string_template']];
        if ($dryRun) {
            return self::preview('set-template', $level, $current, ['query_string_template' => ['from' => $current['query_string_template'], 'to' => $template]])
                + ['previous' => $previous] + ($current['query_string_template'] === $template ? ['unchanged' => true] : []);
        }
        if ($current['query_string_template'] === $template) {
            return ['dry_run' => false, 'unchanged' => true, 'action' => 'set-template', 'level' => $level, 'record' => $current, 'previous' => $previous];
        }
        $done = $this->written(
            $this->api->post($key, self::path($level) . '/' . $objectId, ['landing_page_configuration' => ['query_string_template' => $template]]),
            $key,
            $level,
            $objectId,
            'set the tracking template of ' . $objectId,
            static fn (array $record): bool => $record['query_string_template'] === $template
        );

        return ['action' => 'set-template', 'level' => $level, 'record' => $done, 'previous' => $previous];
    }

    /**
     * Add conversion event settings to a campaign's (the ones setup made when $ids is empty), keeping the ones it
     * has. Null when the account has no such connection.
     *
     * @param list<string> $ids
     * @return array<string, mixed>|null
     */
    public function attachEventSettings(int $userId, int $connectionId, string $campaignId, array $ids, bool $dryRun): ?array
    {
        $connection = $this->store->forCalling($userId, $connectionId);
        if ($connection === null) {
            return null;
        }
        $key = $connection['credentials']['advertiser_api_key'] ?? '';
        $campaignId = self::objectId($campaignId, 'id');
        if ($ids === []) {
            foreach ((array) ($connection['setup']['event_settings'] ?? []) as $setting) {
                if (is_array($setting) && is_string($setting['id'] ?? null)) {
                    $ids[] = $setting['id'];
                }
            }
            if ($ids === []) {
                throw new AdConnectionInputException('event_setting_ids', 'Setup has made no event settings for this connection yet: run p202 ad-connection setup, or name the event settings (ces_…) to attach.');
            }
        }
        foreach ($ids as $id) {
            self::objectId($id, 'event_setting_ids');
        }
        $current = self::shape('campaigns', $this->read($key, 'campaigns', $campaignId));
        $had = $current['conversion_event_setting_ids'];
        // OpenAI replaces the list: only a list it answered means what the campaign has. A missing or unreadable
        // one is not "none", or the write would remove the campaign's own (CLAUDE.md #4).
        if (!is_array($had)) {
            throw new AdPlatformUnavailable(
                AdPlatformUnavailable::UNREADABLE,
                'OpenAI\'s answer for ' . $campaignId . ' has no readable list of its conversion event settings, so they cannot be added to: nothing was sent.',
                nothingDone: true
            );
        }
        $merged = array_values(array_unique([...$had, ...$ids]));
        $change = ['conversion_event_setting_ids' => ['from' => $had, 'to' => $merged]];
        if ($dryRun || $merged === $had) {
            return array_replace(self::preview('attach-event-settings', 'campaigns', $current, $change), $dryRun ? [] : ['dry_run' => false, 'unchanged' => true]);
        }
        $sorted = $merged;
        sort($sorted);
        $done = $this->written(
            $this->api->post($key, 'campaigns/' . $campaignId, ['conversion_event_setting_ids' => $merged]),
            $key,
            'campaigns',
            $campaignId,
            'attach event settings to ' . $campaignId,
            static function (array $record) use ($sorted): bool {
                $now = $record['conversion_event_setting_ids'];
                if (!is_array($now)) {
                    return false;
                }
                sort($now);

                return $now === $sorted;
            }
        );

        return ['action' => 'attach-event-settings', 'level' => 'campaigns', 'record' => $done, 'previous' => ['conversion_event_setting_ids' => $had]];
    }

    /**
     * Replace an ad group's context hints. OpenAI replaces the list whole, so a write names the list it was made
     * against ($expected, the dry run's `expected`) and is refused when OpenAI's differs (someone changed it since):
     * the previous list is answered, to put back. Null when the account has no such connection.
     *
     * @param list<string> $hints
     * @param list<string>|null $expected
     * @return array<string, mixed>|null
     */
    public function setHints(int $userId, int $connectionId, string $adGroupId, array $hints, ?array $expected, bool $dryRun): ?array
    {
        $hints = self::hints($hints, 'hints');
        $key = $this->key($userId, $connectionId);
        if ($key === null) {
            return null;
        }
        $adGroupId = self::objectId($adGroupId, 'id');
        $current = self::shape('ad-groups', $this->read($key, 'ad-groups', $adGroupId));
        $had = $current['context_hints'];
        if (!is_array($had)) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'OpenAI\'s answer for ' . $adGroupId . ' has no readable list of its context hints, so they cannot be replaced: nothing was sent.', nothingDone: true);
        }
        $diff = self::hintDiff($had, $hints);
        $previous = ['context_hints' => $had];
        if ($dryRun) {
            return self::preview('set-hints', 'ad-groups', $current, ['context_hints' => $diff]) + ['expected' => $had, 'previous' => $previous]
                + ($diff['added'] === [] && $diff['removed'] === [] ? ['unchanged' => true] : []);
        }
        if ($expected === null) {
            throw new AdConnectionInputException('expected', 'expected is required: the hints the change was made against, as the dry run answers them (expected), so a list someone changed since is not overwritten. Nothing was sent.');
        }
        $expected = self::hints($expected, 'expected', true);
        if (!self::sameList($had, $expected)) {
            $now = self::hintDiff($expected, $had);
            throw new AdConnectionInputException('expected', $adGroupId . '\'s context hints changed at OpenAI since this change was made ('
                . count($now['added']) . ' added, ' . count($now['removed']) . ' removed): make the change again from the list it has now. Nothing was sent.', self::STALE);
        }
        if ($diff['added'] === [] && $diff['removed'] === []) {
            return ['dry_run' => false, 'unchanged' => true, 'action' => 'set-hints', 'level' => 'ad-groups', 'record' => $current, 'previous' => $previous];
        }
        $done = $this->written(
            $this->api->post($key, 'ad_groups/' . $adGroupId, ['context_hints' => $hints]),
            $key,
            'ad-groups',
            $adGroupId,
            'replace the context hints of ' . $adGroupId,
            static fn (array $record): bool => is_array($record['context_hints']) && self::sameList($record['context_hints'], $hints)
        );

        return ['action' => 'set-hints', 'level' => 'ad-groups', 'record' => $done, 'change' => ['context_hints' => $diff], 'previous' => $previous];
    }

    /**
     * Set an ad group's target average cost per conversion (Target CPA), in the ad account's currency. An ad group
     * on another bid strategy is moved to Target CPA only when $switch says so, since that changes how it bids. The
     * billing event and audience multipliers are kept. OpenAI documents no way to remove a target. Null when the
     * account has no such connection.
     *
     * @return array<string, mixed>|null
     */
    public function setTarget(
        int $userId,
        int $connectionId,
        string $adGroupId,
        string $target,
        bool $switch,
        bool $dryRun,
        ?int $checkedTargetMicros = null,
    ): ?array {
        $micros = self::micros($target, 'target');
        $key = $this->key($userId, $connectionId);
        if ($key === null) {
            return null;
        }
        $adGroupId = self::objectId($adGroupId, 'id');
        $source = $this->read($key, 'ad-groups', $adGroupId);
        $current = self::shape('ad-groups', $source);
        $bidding = self::bidForWrite($adGroupId, $source['bidding_config'] ?? null, $current['bidding_config']);
        $on = $bidding['target_strategy'] === 'target_cpa';
        if ($checkedTargetMicros !== null && (!$on || $bidding['target_micros'] !== $checkedTargetMicros)) {
            throw new AdConnectionInputException(
                'target',
                $adGroupId . '\'s Target CPA changed since the AI agent limits checked it. Check it again. Nothing was sent.',
                self::STALE
            );
        }
        if (!$on && !$switch) {
            $now = $bidding['target_strategy'] ?? $bidding['strategy'] ?? 'automatic bidding';
            throw new AdConnectionInputException('switch_strategy', $adGroupId . ' bids by ' . $now . ', not Target CPA: send switch_strategy true to move it to Target CPA at this target (it changes how the ad group bids), or change it in ChatGPT Ads Manager. Nothing was sent.');
        }
        $to = ['strategy' => 'target_cpa', 'target_micros' => $micros];
        $change = [
            'strategy' => ['from' => $bidding['target_strategy'] ?? $bidding['strategy'], 'to' => 'target_cpa'],
            'target_micros' => ['from' => $bidding['target_micros'], 'to' => $micros],
        ];
        $previous = ['bidding_config' => $bidding];
        $same = $on && $bidding['target_micros'] === $micros;
        if ($dryRun) {
            return self::preview('set-target', 'ad-groups', $current, $change) + ['previous' => $previous] + ($same ? ['unchanged' => true] : []);
        }
        if ($same) {
            return ['dry_run' => false, 'unchanged' => true, 'action' => 'set-target', 'level' => 'ad-groups', 'record' => $current, 'previous' => $previous];
        }
        $body = ['billing_event_type' => $bidding['billing_event_type']] + $to;
        if ($bidding['custom_audience_bid_multipliers'] !== null) {
            $body['custom_audience_bid_multipliers'] = $bidding['custom_audience_bid_multipliers'];
        }
        $done = $this->written(
            $this->api->post($key, 'ad_groups/' . $adGroupId, ['bidding_config' => $body]),
            $key,
            'ad-groups',
            $adGroupId,
            'set the target of ' . $adGroupId,
            static fn (array $record): bool => ($record['bidding_config']['target_strategy'] ?? null) === 'target_cpa'
                && ($record['bidding_config']['target_micros'] ?? null) === $micros
        );

        return ['action' => 'set-target', 'level' => 'ad-groups', 'record' => $done, 'change' => $change, 'previous' => $previous];
    }

    /**
     * Create an ad group for one theme in a campaign: its context hints, its bidding copied from $spec['like'] (an
     * ad group of the same campaign, whose billing event OpenAI requires the new one to match) or Target CPA at
     * $spec['target'], and the theme's key in its tracking template so the landing page can tell the themes apart.
     * Paused unless $spec['status'] is active. Null when the account has no such connection.
     *
     * @param array{name: string, hints: list<string>, theme: string, like: string, template?: ?string, target?: ?string, status?: string} $spec
     * @return array<string, mixed>|null
     */
    public function createAdGroup(int $userId, int $connectionId, string $campaignId, array $spec, bool $dryRun): ?array
    {
        $name = trim($spec['name']);
        if (mb_strlen($name) < 3 || mb_strlen($name) > 1000 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new AdConnectionInputException('name', 'name must be 3 to 1000 characters with no control characters.');
        }
        $hints = self::hints($spec['hints'], 'hints');
        $theme = $spec['theme'];
        if (preg_match(self::THEME, $theme) !== 1) {
            throw new AdConnectionInputException('theme', 'theme must be a key of 1 to 40 lowercase letters, digits, _ or -, such as budget_travel: it goes into the tracking template as ' . self::THEME_PARAM . '.');
        }
        $status = $spec['status'] ?? 'paused';
        if ($status !== 'paused' && $status !== 'active') {
            throw new AdConnectionInputException('status', 'status must be paused (the default) or active.');
        }
        $micros = isset($spec['target']) ? self::micros($spec['target'], 'target') : null;
        $given = isset($spec['template']) ? self::template($spec['template']) : null;
        $connection = $this->store->forCalling($userId, $connectionId);
        if ($connection === null) {
            return null;
        }
        $key = $connection['credentials']['advertiser_api_key'] ?? '';
        $campaignId = self::objectId($campaignId, 'id');
        $like = self::objectId($spec['like'], 'like_ad_group');
        $source = $this->campaignGroup($key, $connectionId, $campaignId, $like);
        $model = self::shape('ad-groups', $source);
        $bid = self::newGroupBid($like, $source['bidding_config'] ?? null, $model['bidding_config'], $micros);
        $template = self::themed($given ?? $model['query_string_template'] ?? TrackingTemplate::default(), $theme);
        sort($hints, SORT_STRING);
        $body = [
            'campaign_id' => $campaignId,
            'name' => $name,
            'status' => $status,
            'context_hints' => $hints,
            'bidding_config' => $bid,
            'landing_page_configuration' => ['query_string_template' => $template],
        ];
        if ($dryRun) {
            return [
                'dry_run' => true, 'action' => 'create-ad-group', 'level' => 'ad-groups', 'campaign_id' => $campaignId,
                'connection_id' => $connectionId, 'account_ref' => $connection['account_ref'],
                'like_ad_group' => $model, 'create' => $body,
            ];
        }
        // A retry of the same direct request uses the same key even when its
        // source group changed. A changed body with that key cannot be a second
        // create while OpenAI retains the original idempotency record.
        $intent = ['direct', $userId, $connectionId, $connection['account_ref'], $campaignId, $name, $theme, $like, $given, $micros, $status, $hints];
        $idempotency = hash('sha256', json_encode($intent, JSON_THROW_ON_ERROR));

        return $this->sendAdGroupCreate($key, $connectionId, $body, $idempotency);
    }

    /**
     * The status of an ad group and the bid a copy of it would be sent with now, for the AI agent limits to compare a
     * new or turned-on ad group with. Null when the account has no such connection.
     *
     * @return array{status: ?string, bid: array<string, mixed>}|null
     */
    public function groupBid(int $userId, int $connectionId, string $adGroupId): ?array
    {
        $key = $this->key($userId, $connectionId);
        if ($key === null) {
            return null;
        }
        $source = $this->read($key, 'ad-groups', $adGroupId);
        $model = self::shape('ad-groups', $source);
        if ($model['id'] !== $adGroupId) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, "OpenAI's answer for $adGroupId is not that ad group.");
        }

        return ['status' => $model['status'], 'bid' => self::newGroupBid($adGroupId, $source['bidding_config'] ?? null, $model['bidding_config'], null)];
    }

    /**
     * The bid a new ad group is sent with: the one of $like, or Target CPA at $micros with $like's other settings.
     *
     * @param array<string, mixed>|null $model $raw after read normalization
     * @return array<string, mixed>
     */
    private static function newGroupBid(string $like, mixed $raw, ?array $model, ?int $micros): array
    {
        $bidding = self::bidForWrite($like, $raw, $model);
        $bid = ['billing_event_type' => $bidding['billing_event_type']];
        if ($micros !== null) {
            $bid += ['strategy' => 'target_cpa', 'target_micros' => $micros];
        } else {
            $copy = self::copyBid($raw, $bidding);
            if ($copy === null) {
                throw new AdPlatformUnavailable(
                    AdPlatformUnavailable::UNREADABLE,
                    "OpenAI returned incomplete or unsupported bidding settings for $like. "
                    . 'Choose an ad group with readable bids or pass an explicit Target CPA. Nothing was sent.',
                    nothingDone: true
                );
            }
            $bid += $copy;
        }
        if ($bidding['custom_audience_bid_multipliers'] !== null) {
            $bid['custom_audience_bid_multipliers'] = $bidding['custom_audience_bid_multipliers'];
        }

        return $bid;
    }

    /**
     * Even a new Target CPA must keep the billing event and any audience multipliers.
     *
     * @param array<string, mixed>|null $bid
     * @return array<string, mixed>
     */
    private static function bidForWrite(string $id, mixed $raw, ?array $bid): array
    {
        if (
            !is_array($raw) || $bid === null || trim((string) $bid['billing_event_type']) === ''
            || (isset($raw['custom_audience_bid_multipliers']) && $bid['custom_audience_bid_multipliers'] === null)
        ) {
            throw new AdPlatformUnavailable(
                AdPlatformUnavailable::UNREADABLE,
                "OpenAI returned an unreadable billing event or audience bid multipliers for $id. Nothing was sent.",
                nothingDone: true
            );
        }
        foreach ($raw['custom_audience_bid_multipliers'] ?? [] as $i => $multiplier) {
            foreach ($multiplier as $field => $value) {
                if ($value !== null && !isset($bid['custom_audience_bid_multipliers'][$i][$field])) {
                    throw new AdPlatformUnavailable(
                        AdPlatformUnavailable::UNREADABLE,
                        "OpenAI returned an unsupported audience bid setting for $id. Nothing was sent.",
                        nothingDone: true
                    );
                }
            }
        }

        return $bid;
    }

    /**
     * Bid fields to send for a readable source, or null when a copy would
     * change its strategy or leave out a setting, such as a cap in a field
     * not known here. An empty array is OpenAI's intentional AutoBid.
     *
     * @param array<string, mixed> $raw source fields before read normalization
     * @param array<string, mixed> $bid normalized bidding fields
     * @return array<string, int|string>|null
     */
    private static function copyBid(array $raw, array $bid): ?array
    {
        foreach ($raw as $field => $value) {
            if ($value !== null && ($bid[$field] ?? null) === null) {
                return null;
            }
        }
        $strategy = $bid['strategy'];
        $target = $bid['target_strategy'];
        if (
            $target !== null && (!in_array($target, ['target_cpa', 'target_cpc'], true)
            || !in_array($strategy, [null, 'automated_bid', $target], true))
        ) {
            return null;
        }
        $strategy = $target ?? $strategy;
        $amount = $bid['target_micros'];
        $cap = $bid['max_bid_micros'];

        return match ($strategy) {
            null, 'automated_bid' => $amount === null && $cap === null ? [] : null,
            'maximize_clicks', 'maximize_conversions' => $amount === null && $cap === null
                ? ['strategy' => $strategy] : null,
            'fixed_bid' => $amount === null && is_int($cap) && $cap > 0
                ? ['strategy' => $strategy, 'max_bid_micros' => $cap] : null,
            'target_cpa', 'target_cpc' => $cap === null && is_int($amount) && $amount > 0
                ? ['strategy' => $strategy, 'target_micros' => $amount] : null,
            default => null,
        };
    }

    /**
     * Apply the server-generated preview recorded with the staged approval.
     * No model reread can change the approved bid or landing-page template.
     *
     * @param array<string, mixed>|null $preview
     * @return array<string, mixed>|null
     */
    public function applyAdGroupPreview(int $userId, int $connectionId, string $campaignId, ?array $preview, string $changeId): ?array
    {
        $connection = $this->store->forCalling($userId, $connectionId);
        if ($connection === null) {
            return null;
        }
        $campaignId = self::objectId($campaignId, 'id');
        $body = $preview['create'] ?? null;
        if (
            ($preview['action'] ?? null) !== 'create-ad-group' || ($preview['dry_run'] ?? null) !== true
            || ($preview['connection_id'] ?? null) !== $connectionId
            || ($preview['account_ref'] ?? null) !== $connection['account_ref']
            || !is_array($body) || ($body['campaign_id'] ?? null) !== $campaignId || $changeId === ''
        ) {
            throw new AdConnectionInputException('preview', 'This approval has no saved create preview for this connection and campaign. Stage the ad group again with a fresh preview. Nothing was sent.', self::STALE);
        }
        $idempotency = hash('sha256', json_encode(['staged', $userId, $connectionId, $connection['account_ref'], $campaignId, $changeId], JSON_THROW_ON_ERROR));

        return $this->sendAdGroupCreate(
            $connection['credentials']['advertiser_api_key'] ?? '',
            $connectionId,
            $body,
            $idempotency
        );
    }

    /**
     * @param array<string, mixed> $body Created by this class, possibly read back from a staged preview.
     * @return array<string, mixed>
     */
    private function sendAdGroupCreate(
        #[\SensitiveParameter] string $key,
        int $connectionId,
        array $body,
        string $idempotency
    ): array {
        $answer = $this->api->post($key, 'ad_groups', $body, $idempotency);
        $campaignId = (string) $body['campaign_id'];
        $name = (string) $body['name'];
        if ($answer->isOk()) {
            $record = self::shape('ad-groups', $answer->json);
            $id = $record['id'];
            if (is_string($id) && str_starts_with($id, 'adgrp_') && preg_match(self::OBJECT_ID, $id) === 1) {
                $differences = self::createdGroupDifferences($record, $body);
                $result = [
                    'action' => 'create-ad-group', 'level' => 'ad-groups', 'campaign_id' => $campaignId,
                    'id' => $id, 'record' => $record, 'created' => true, 'verified' => $differences === [],
                ];
                if ($differences !== []) {
                    $result['unverified_fields'] = $differences;
                    $result['warning'] = 'OpenAI created ad group ' . $id . ', but the saved settings differ or were not returned. Read that ad group and review it before activation.';
                }

                return $result;
            }
        } elseif ($answer->kind !== AdvertiserAnswer::UNAVAILABLE || str_starts_with((string) $answer->error, 'not sent')) {
            $this->called($answer, 'create the ad group ' . $name);
        }
        // An answer that could be a create that landed: never "try again" (CLAUDE.md #13).
        throw new AdPlatformUnavailable(
            AdPlatformUnavailable::UNCONFIRMED,
            "OpenAI did not confirm the ad group $name in $campaignId. It may have been created. "
            . "Run p202 ad-campaign list $connectionId --level ad-groups --campaign-id $campaignId --json "
            . 'and reconcile the result before making another create.',
            ['action' => 'create-ad-group', 'connection_id' => $connectionId, 'campaign_id' => $campaignId]
        );
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $body
     * @return list<string>
     */
    private static function createdGroupDifferences(array $record, array $body): array
    {
        $differences = [];
        $fields = [
            'name' => $body['name'],
            'status' => $body['status'],
            'query_string_template' => $body['landing_page_configuration']['query_string_template'],
        ];
        foreach ($fields as $field => $expected) {
            if ($record[$field] !== $expected) {
                $differences[] = $field;
            }
        }
        if (!is_array($record['context_hints']) || !self::sameList($record['context_hints'], $body['context_hints'])) {
            $differences[] = 'context_hints';
        }

        $bid = $body['bidding_config'];
        $saved = $record['bidding_config'];
        $strategy = $bid['strategy'] ?? 'automated_bid';
        $savedStrategy = $saved['target_strategy'] ?? $saved['strategy'] ?? 'automated_bid';
        $expectedMultipliers = $bid['custom_audience_bid_multipliers'] ?? [];
        $savedMultipliers = $saved['custom_audience_bid_multipliers'] ?? [];
        sort($expectedMultipliers);
        sort($savedMultipliers);
        if (
            $saved === null || $saved['billing_event_type'] !== $bid['billing_event_type']
            || $savedStrategy !== $strategy
            || $saved['target_micros'] !== ($bid['target_micros'] ?? null)
            || ($strategy === 'fixed_bid' && $saved['max_bid_micros'] !== ($bid['max_bid_micros'] ?? null))
            || $savedMultipliers !== $expectedMultipliers
        ) {
            $differences[] = 'bidding_config';
        }

        return $differences;
    }

    /**
     * An ad group of a campaign, found by listing the campaign's ad groups (OpenAI's ad group has no campaign id
     * to compare), so a bidding model from another campaign is refused.
     *
     * @return array<string, mixed>
     */
    private function campaignGroup(
        #[\SensitiveParameter] string $key,
        int $connectionId,
        string $campaignId,
        string $adGroupId
    ): array {
        $after = null;
        for ($page = 0; $page < self::CAMPAIGN_GROUP_PAGES; $page++) {
            $query = ['campaign_id' => $campaignId, 'limit' => self::MAX_PAGE_LIMIT];
            if ($after !== null) {
                $query['after'] = $after;
            }
            $answer = $this->called($this->api->get($key, 'ad_groups', $query), 'list the ad groups of ' . $campaignId);
            $rows = $answer['data'] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'OpenAI\'s answer has no list of ' . $campaignId . '\'s ad groups.');
            }
            foreach ($rows as $row) {
                if (is_array($row) && ($row['id'] ?? null) === $adGroupId) {
                    return $row;
                }
            }
            $last = $answer['last_id'] ?? null;
            if (($answer['has_more'] ?? false) !== true || !is_string($last) || $last === '') {
                throw new AdConnectionInputException(
                    'like_ad_group',
                    "$adGroupId is not an ad group of $campaignId. Choose one from "
                    . "p202 ad-campaign list $connectionId --level ad-groups --campaign-id $campaignId --json."
                );
            }
            $after = self::cursor($last);
        }
        throw new AdConnectionInputException('like_ad_group', $adGroupId . ' was not among the first ' . (self::CAMPAIGN_GROUP_PAGES * self::MAX_PAGE_LIMIT) . ' ad groups of ' . $campaignId . ': name one of its newer ad groups.');
    }

    /**
     * Context hints as OpenAI takes them: a list of text, each trimmed, not empty, without control characters and
     * at most MAX_HINT_CHARS, none twice, at most MAX_HINTS. $asSent reads a list that came from OpenAI (expected),
     * keeping each hint as it is.
     *
     * @return list<string>
     */
    public static function hints(mixed $hints, string $field, bool $asSent = false): array
    {
        if (!is_array($hints) || !array_is_list($hints)) {
            throw new AdConnectionInputException($field, $field . ' must be a list of context hints (text).');
        }
        if (!$asSent && $hints === []) {
            throw new AdConnectionInputException($field, 'Provide at least one context hint.');
        }
        if (count($hints) > self::MAX_HINTS) {
            throw new AdConnectionInputException($field, $field . ' has ' . count($hints) . ' hints; OpenAI takes at most ' . self::MAX_HINTS . ' an ad group.');
        }
        $out = [];
        $seen = [];
        foreach ($hints as $i => $hint) {
            if (!is_string($hint)) {
                throw new AdConnectionInputException($field, $field . '[' . $i . '] must be text.');
            }
            if ($asSent) {
                $out[] = $hint;
                continue;
            }
            $hint = trim($hint);
            if ($hint === '' || mb_strlen($hint) > self::MAX_HINT_CHARS || preg_match('/[\x00-\x1f\x7f]/', $hint) === 1) {
                throw new AdConnectionInputException($field, $field . '[' . $i . '] must be 1 to ' . self::MAX_HINT_CHARS . ' characters with no control characters.');
            }
            if (isset($seen[$hint])) {
                throw new AdConnectionInputException($field, $field . '[' . $i . '] repeats "' . $hint . '": give each hint once.');
            }
            $seen[$hint] = true;
            $out[] = $hint;
        }

        return $out;
    }

    /**
     * A money amount in the account currency as exact micros: digits with up to 6 decimals, above 0, at most
     * MAX_TARGET. Read as text, never through a float.
     */
    public static function micros(mixed $amount, string $field): int
    {
        if (!is_string($amount) || preg_match('/\A(\d{1,7})(?:\.(\d{1,6}))?\z/D', $amount, $m) !== 1) {
            throw new AdConnectionInputException($field, $field . ' must be an amount in the ad account\'s currency, as text with up to 6 decimals, such as "42.50".');
        }
        $micros = (int) $m[1] * 1_000_000 + (int) str_pad($m[2] ?? '', 6, '0');
        if ($micros < 1 || $micros > (int) self::MAX_TARGET * 1_000_000) {
            throw new AdConnectionInputException($field, $field . ' must be above 0 and at most ' . self::MAX_TARGET . '.');
        }

        return $micros;
    }

    /** $template with THEME_PARAM set to $theme: replaced where it is, added at the end where it is not. */
    public static function themed(string $template, string $theme): string
    {
        $template = self::template($template);
        $parts = [];
        $set = false;
        foreach (explode('&', $template) as $part) {
            if ($part === '') {
                continue;
            }
            if (strtolower(explode('=', $part, 2)[0]) === self::THEME_PARAM) {
                if (!$set) {
                    $parts[] = self::THEME_PARAM . '=' . $theme;
                    $set = true;
                }
                continue;
            }
            $parts[] = $part;
        }
        if (!$set) {
            $parts[] = self::THEME_PARAM . '=' . $theme;
        }

        return self::template(implode('&', $parts));
    }

    /**
     * @param list<string> $from
     * @param list<string> $to
     * @return array{added: list<string>, removed: list<string>, kept: int, from_count: int, to_count: int}
     */
    private static function hintDiff(array $from, array $to): array
    {
        $added = array_values(array_diff($to, $from));
        $removed = array_values(array_diff($from, $to));

        return ['added' => $added, 'removed' => $removed, 'kept' => count($to) - count($added), 'from_count' => count($from), 'to_count' => count($to)];
    }

    /** Whether setHints() takes $expected for the hints OpenAI has now. */
    public static function sameHints(array $now, mixed $expected): bool
    {
        try {
            return self::sameList(self::hints($now, 'now', true), self::hints($expected, 'expected', true));
        } catch (AdConnectionInputException) {
            return false;
        }
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function sameList(array $a, array $b): bool
    {
        sort($a, SORT_STRING);
        sort($b, SORT_STRING);

        return $a === $b;
    }

    /**
     * An ad group's bidding settings as OpenAI answers them, each field null where its answer has none.
     *
     * @return array{billing_event_type: ?string, strategy: ?string, target_strategy: ?string, max_bid_micros: ?int, target_micros: ?int, custom_audience_bid_multipliers: ?list<array<string, mixed>>}|null
     */
    private static function bidding(mixed $config): ?array
    {
        if (!is_array($config)) {
            return null;
        }
        $string = static fn (string $k): ?string => is_string($config[$k] ?? null) ? $config[$k] : null;
        $int = static fn (string $k): ?int => is_int($config[$k] ?? null) ? $config[$k] : null;
        $multipliers = null;
        if (is_array($config['custom_audience_bid_multipliers'] ?? null) && array_is_list($config['custom_audience_bid_multipliers'])) {
            $multipliers = [];
            foreach ($config['custom_audience_bid_multipliers'] as $m) {
                if (!is_array($m) || !is_string($m['custom_audience_id'] ?? null) || !is_int($m['bid_multiplier_micros'] ?? null)) {
                    $multipliers = null;
                    break;
                }
                $multipliers[] = ['custom_audience_id' => $m['custom_audience_id'], 'bid_multiplier_micros' => $m['bid_multiplier_micros']];
            }
        }

        return [
            'billing_event_type' => $string('billing_event_type'),
            'strategy' => $string('strategy'),
            'target_strategy' => $string('target_strategy'),
            'max_bid_micros' => $int('max_bid_micros'),
            'target_micros' => $int('target_micros'),
            'custom_audience_bid_multipliers' => $multipliers,
        ];
    }

    /**
     * Spend (major units of the ad account's currency, as OpenAI's Reporting reference says of spend, CPC and CPM;
     * budgets, unlike it, are micros), impressions and clicks by campaign over whole days in the ad account's own time zone ($since to $until,
     * both included; yesterday when both are null), as OpenAI reports them now. Null when the account has no such
     * connection.
     *
     * @return array<string, mixed>|null
     */
    public function spend(int $userId, int $connectionId, ?string $since, ?string $until, int $now): ?array
    {
        $connection = $this->store->get($userId, $connectionId);
        if ($connection === null) {
            return null;
        }
        $account = (array) $connection['account'];
        $timezone = (string) ($account['timezone'] ?? '');
        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Exception) {
            throw new AdConnectionInputException('connection', 'The ad account\'s time zone ' . $timezone . ' is not one this server knows, so its days cannot be named; p202 ad-connection check reads it again.');
        }
        [$since, $until] = self::days($since, $until, $zone, $now);
        $key = $this->key($userId, $connectionId) ?? throw new \RuntimeException('ad connection ' . $connectionId . ' was deleted while its spend was read');
        $range = json_encode(['type' => 'date_range', 'since' => $since, 'until' => $until], JSON_THROW_ON_ERROR);
        $campaigns = [];
        $after = null;
        $cursors = [];
        for ($page = 0; $page < self::SPEND_MAX_PAGES; $page++) {
            $answer = $this->called($this->api->get($key, 'ad_account/insights', [
                'time_granularity' => 'none',
                'aggregation_level' => 'campaign',
                'fields' => ['campaign.id', 'campaign.name', 'campaign.impressions', 'campaign.clicks', 'campaign.spend'],
                'time_ranges' => [$range],
                'limit' => self::SPEND_PAGE,
            ] + ($after === null ? [] : ['after' => $after])), 'read spend');
            $rows = $answer['data'] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'OpenAI\'s spend answer has no list of campaigns.');
            }
            foreach ($rows as $row) {
                $campaigns[] = self::spendRow($row, $campaigns);
            }
            if (($answer['has_more'] ?? false) !== true) {
                $after = null;
                break;
            }
            // A next page needs a cursor that moves on: one seen before would read a page twice and count it twice.
            $last = $answer['last_id'] ?? null;
            if (!is_string($last) || $last === '' || isset($cursors[$last])) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'OpenAI\'s spend answer says more follow but gives no new cursor, so the rest cannot be read without counting a page twice.');
            }
            $cursors[$last] = true;
            $after = $last;
        }
        if ($after !== null) {
            throw new AdConnectionInputException('since', 'The account has more than ' . (self::SPEND_PAGE * self::SPEND_MAX_PAGES) . ' campaigns with spend in that window; ask for fewer days.');
        }
        usort($campaigns, static fn (array $a, array $b): int => $b['spend'] <=> $a['spend']);

        return [
            'since' => $since,
            'until' => $until,
            'timezone' => $timezone,
            'currency' => (string) ($account['currency'] ?? ''),
            'currency_matches_account' => $connection['currency_matches_account'],
            'total' => [
                'impressions' => array_sum(array_column($campaigns, 'impressions')),
                'clicks' => array_sum(array_column($campaigns, 'clicks')),
                'spend' => round((float) array_sum(array_column($campaigns, 'spend')), 6),
            ],
            'campaigns' => $campaigns,
            'note' => 'As OpenAI reports it now, in the ad account\'s currency: spend settles later than clicks, so the last days can still change.',
        ];
    }

    /** The OpenAI path of a level, or a refusal naming the levels. */
    public static function path(string $level): string
    {
        return self::LEVELS[$level] ?? throw new AdConnectionInputException('level', 'level must be one of: ' . implode(', ', array_keys(self::LEVELS)) . '.');
    }

    /** An OpenAI object id (cmpn_…, adgrp_…, ad_…, ces_…): it goes into a request path, so nothing else may. */
    public static function objectId(string $id, string $field): string
    {
        if (preg_match(self::OBJECT_ID, $id) !== 1) {
            throw new AdConnectionInputException($field, $field . ' must be an id as ChatGPT Ads shows it (cmpn_…, adgrp_…, ad_…, ces_…): letters, _, then letters, digits or -.');
        }

        return $id;
    }

    /**
     * A tracking template OpenAI takes: at most 2048 characters, a query string with no spaces or control characters,
     * and no parameter OpenAI reserves (ChatGptAdsSource::RESERVED_KEYS), which it adds to the URL itself.
     */
    public static function template(string $template): string
    {
        $template = ltrim(trim($template), '?');
        if ($template === '' || strlen($template) > TrackingTemplate::MAX_LENGTH || preg_match('/[\x00-\x20\x7f#]/', $template) === 1) {
            throw new AdConnectionInputException('template', 'template must be a query string of at most ' . TrackingTemplate::MAX_LENGTH . ' characters with no spaces or #, such as ' . TrackingTemplate::default() . '.');
        }
        $reserved = ChatGptAdsSource::reservedKeysIn($template);
        if ($reserved !== []) {
            throw new AdConnectionInputException('template', 'template must not set ' . implode(' or ', $reserved)
                . ': OpenAI adds its click id (oppref) to the ad\'s URL itself and refuses a template that sets it. Take ' . implode(', ', $reserved)
                . ' out (Prosper202 still records it from the URL), as in ' . TrackingTemplate::default() . '. Nothing was sent.');
        }

        return $template;
    }

    /**
     * The days asked for, checked: YYYY-MM-DD, $since not after $until, at most SPEND_MAX_DAYS, none after today
     * in $zone. Both null is yesterday there.
     *
     * @return array{0: string, 1: string}
     */
    public static function days(?string $since, ?string $until, \DateTimeZone $zone, int $now): array
    {
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
        if ($since === null && $until === null) {
            $yesterday = \DateTimeImmutable::createFromFormat('!Y-m-d', $today, $zone);
            $day = $yesterday === false ? $today : $yesterday->modify('-1 day')->format('Y-m-d');

            return [$day, $day];
        }
        if ($since === null || $until === null) {
            throw new AdConnectionInputException($since === null ? 'since' : 'until', 'Give since and until together (YYYY-MM-DD, in the ad account\'s time zone), or neither for yesterday.');
        }
        $parsed = [];
        foreach (['since' => $since, 'until' => $until] as $field => $value) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
            if ($day === false || $day->format('Y-m-d') !== $value) {
                throw new AdConnectionInputException($field, $field . ' must be a date, YYYY-MM-DD.');
            }
            $parsed[$field] = $day;
        }
        if ($parsed['since'] > $parsed['until']) {
            throw new AdConnectionInputException('since', 'since is after until.');
        }
        if ($until > $today) {
            throw new AdConnectionInputException('until', 'until is after today (' . $today . ' in the ad account\'s time zone).');
        }
        if ((int) $parsed['since']->diff($parsed['until'])->days >= self::SPEND_MAX_DAYS) {
            throw new AdConnectionInputException('since', 'At most ' . self::SPEND_MAX_DAYS . ' days at a time.');
        }

        return [$since, $until];
    }

    /**
     * A campaign, ad group or ad as Prosper202 shows it: what decides whether it serves and what it costs.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function shape(string $level, array $row): array
    {
        $string = static fn (string $k): ?string => is_string($row[$k] ?? null) ? $row[$k] : null;
        $issues = [];
        foreach ((array) ($row['serving_issues'] ?? []) as $issue) {
            if (is_array($issue) && is_string($issue['code'] ?? null)) {
                $issues[] = $issue['code'];
            }
        }
        $landing = is_array($row['landing_page_configuration'] ?? null) ? $row['landing_page_configuration'] : [];
        $shaped = [
            'id' => $string('id'),
            'name' => $string('name'),
            'status' => $string('status'),
            'serving_issues' => $issues,
            'query_string_template' => is_string($landing['query_string_template'] ?? null) ? $landing['query_string_template'] : null,
        ];
        if ($level === 'campaigns') {
            $budget = is_array($row['budget'] ?? null) ? $row['budget'] : [];
            $micros = static fn (string $k): ?int => is_int($budget[$k] ?? null) ? $budget[$k] : null;
            $shaped += [
                'budget' => ['daily_spend_limit_micros' => $micros('daily_spend_limit_micros'), 'lifetime_spend_limit_micros' => $micros('lifetime_spend_limit_micros')],
                'bidding_type' => $string('bidding_type'),
                'start_time' => is_int($row['start_time'] ?? null) ? $row['start_time'] : null,
                'end_time' => is_int($row['end_time'] ?? null) ? $row['end_time'] : null,
                // null when OpenAI's answer has no list of ids: not the same as none (attachEventSettings).
                'conversion_event_setting_ids' => self::idList($row['conversion_event_setting_ids'] ?? null),
            ];
        }
        if ($level === 'ad-groups') {
            $shaped += [
                // null when OpenAI's answer has no list: not the same as none (setHints).
                'context_hints' => self::idList($row['context_hints'] ?? null),
                'bidding_config' => self::bidding($row['bidding_config'] ?? null),
            ];
        }
        if ($level === 'ads') {
            $review = is_array($row['review'] ?? null) ? $row['review'] : [];
            $shaped += [
                'review_status' => $string('review_status'),
                'review_reason' => is_string($review['reason'] ?? null) ? $review['reason'] : null,
            ];
        }

        return $shaped;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, array{from: mixed, to: mixed}> $change
     * @return array<string, mixed>
     */
    private static function preview(string $action, string $level, array $record, array $change): array
    {
        return ['dry_run' => true, 'action' => $action, 'level' => $level, 'record' => $record, 'change' => $change];
    }

    /** @return array<string, mixed> */
    private function read(#[\SensitiveParameter] string $key, string $level, string $objectId): array
    {
        $objectId = self::objectId($objectId, 'id');

        return $this->called($this->api->get($key, self::path($level) . '/' . $objectId, ['include' => ['serving_issues']]), 'read ' . $objectId);
    }

    /** The connection's Advertiser API key; null when the account has no such connection. */
    private function key(int $userId, int $connectionId): ?string
    {
        $connection = $this->store->forCalling($userId, $connectionId);

        return $connection === null ? null : ($connection['credentials']['advertiser_api_key'] ?? '');
    }

    /**
     * An answer's JSON, or the refusal that says why there is none. For a read, or a write written() knows was not
     * applied, so nothing was changed.
     *
     * @throws AdPlatformUnavailable when OpenAI was not reached or is limiting requests: nothing about the request
     * @return array<string, mixed>
     */
    private function called(AdvertiserAnswer $answer, string $what): array
    {
        if ($answer->isOk()) {
            return $answer->json;
        }
        $said = 'Could not ' . $what . ': ' . $answer->error . '.';
        if ($answer->kind === AdvertiserAnswer::RATE_LIMITED || $answer->kind === AdvertiserAnswer::UNAVAILABLE) {
            $reason = $answer->kind === AdvertiserAnswer::RATE_LIMITED ? AdPlatformUnavailable::RATE_LIMITED : AdPlatformUnavailable::UNREACHABLE;

            throw new AdPlatformUnavailable($reason, $said, nothingDone: true);
        }
        [$field, $why] = match ($answer->kind) {
            AdvertiserAnswer::KEY_REFUSED => ['api_key', ' OpenAI refused the stored Advertiser API key: replace it with p202 ad-connection update --api-key-file.'],
            AdvertiserAnswer::NOT_FOUND => ['id', ' This ad account has no such object; list them first.'],
            AdvertiserAnswer::REFUSED => ['connection', ' That is OpenAI refusing it, not a field to change here: sending it again unchanged will not change the answer.'],
            default => ['connection', ''],
        };

        throw new AdConnectionInputException($field, $said . $why, $answer->kind);
    }

    /** @return list<string>|null */
    private static function idList(mixed $ids): ?array
    {
        if (!is_array($ids) || !array_is_list($ids)) {
            return null;
        }
        foreach ($ids as $id) {
            if (!is_string($id)) {
                return null;
            }
        }

        return $ids;
    }

    /**
     * One campaign's row of a spend answer, read strictly: a missing campaign id or a figure that is not a number
     * (null is OpenAI's "no figure", not zero) refuses the answer rather than counting it as 0 (CLAUDE.md #4).
     *
     * @param list<array<string, mixed>> $read the rows read before it
     * @return array{campaign_id: string, name: string, impressions: int, clicks: int, spend: int|float}
     */
    private static function spendRow(mixed $row, array $read): array
    {
        $id = is_array($row) ? ($row['campaign_id'] ?? null) : null;
        if (!is_string($id) || $id === '') {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'OpenAI\'s spend answer has a row that names no campaign.');
        }
        if (in_array($id, array_column($read, 'campaign_id'), true)) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'OpenAI\'s spend answer names campaign ' . $id . ' twice.');
        }
        foreach (['impressions', 'clicks', 'spend'] as $field) {
            $value = $row[$field] ?? null;
            if (!is_int($value) && !($field === 'spend' && is_float($value))) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'OpenAI\'s spend answer gives campaign ' . $id . '\'s ' . $field . ' as ' . get_debug_type($value) . ', not a number, so the total cannot be told.');
            }
        }

        return [
            'campaign_id' => $id,
            'name' => is_string($row['campaign_name'] ?? null) ? $row['campaign_name'] : '',
            'impressions' => $row['impressions'],
            'clicks' => $row['clicks'],
            'spend' => $row['spend'],
        ];
    }

    /**
     * What a write did: the object as OpenAI shows it once $applied says the change is on it. An answer that could
     * be a landed write (no answer, a 5xx, a 2xx that does not show the change) is never answered "try again": the
     * object is read back, and when that does not show the change the write is UNCONFIRMED (CLAUDE.md #13).
     *
     * @param callable(array<string, mixed>): bool $applied
     * @return array<string, mixed>
     */
    private function written(AdvertiserAnswer $answer, #[\SensitiveParameter] string $key, string $level, string $objectId, string $what, callable $applied): array
    {
        $check = 'Read it (p202 ad-campaign get, or the campaigns page) before sending it again.';
        if ($answer->isOk()) {
            $record = self::shape($level, $answer->json);
            if ($record['id'] === $objectId && $applied($record)) {
                return $record;
            }
        } elseif ($answer->kind !== AdvertiserAnswer::UNAVAILABLE || str_starts_with((string) $answer->error, 'not sent')) {
            // Refused, not found, the key, the rate limit, or never sent: nothing was applied.
            $this->called($answer, $what);
        } elseif ($answer->status < 200 || $answer->status >= 300) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREACHABLE, 'Could not ' . $what . ': ' . $answer->error . '. It may have been applied all the same. ' . $check);
        }
        try {
            $now = self::shape($level, $this->read($key, $level, $objectId));
        } catch (AdPlatformUnavailable | AdConnectionInputException $e) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNCONFIRMED, 'OpenAI took the request to ' . $what . ', but its answer does not show the change, and reading '
                . $objectId . ' back failed (' . $e->getMessage() . '): it may have been applied. ' . $check);
        }
        if ($now['id'] === $objectId && $applied($now)) {
            return $now;
        }

        throw new AdPlatformUnavailable(
            AdPlatformUnavailable::UNCONFIRMED,
            'OpenAI answered the request to ' . $what . ', but ' . $objectId . ' does not show it at OpenAI now (status '
                . ($now['status'] ?? 'unknown') . ', tracking template ' . ($now['query_string_template'] ?? 'not set') . '): it is not done. ' . $check,
            ['record' => $now]
        );
    }

    private static function cursor(string $after): string
    {
        if (preg_match('/\A[A-Za-z0-9_:=-]{1,200}\z/D', $after) !== 1) {
            throw new AdConnectionInputException('after', 'after must be the cursor a previous page answered.');
        }

        return $after;
    }
}
