<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Prosper202\AdPlatforms\AdConnectionInputException;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\AdPlatforms\AdPlatformUnavailable;
use Prosper202\AdPlatforms\OpenAiAds\AdvertiserAnswer;
use Prosper202\AdPlatforms\OpenAiAds\AdvertiserApi;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsCampaigns;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsConnections;
use Prosper202\Database\Connection;

/**
 * /ad-connections/{id}/campaigns, /ad-groups, /ads and /spend: a ChatGPT Ads
 * connection's campaigns, ad groups and ads read from OpenAI, paused and
 * activated, their tracking template set, event settings attached to a
 * campaign, and spend by campaign. Every write previews with ?dry_run=1.
 * An object the ad account does not have is a 404; OpenAI not reached, its
 * rate limit and an answer that cannot be used are the ad connections'
 * upstream failures (503 or 429 with Retry-After, 502), never a 422; a
 * write OpenAI's answer does not show done is a 502 `unconfirmed`; OpenAI
 * refusing the request itself is a 409; a refused key is a 422 naming api_key.
 */
final class AdCampaignsController
{
    private readonly AdConnectionStore $store;
    private readonly OpenAiAdsCampaigns $campaigns;

    public function __construct(\mysqli $db, private readonly int $userId, ?AdvertiserApi $api = null)
    {
        $this->store = new AdConnectionStore(new Connection($db));
        $this->campaigns = new OpenAiAdsCampaigns($this->store, $api ?? AdvertiserApi::fromEnvironment(\Api\V3\Support\ServerStateStore::forInstall($db)));
    }

    /** @param array<string, mixed> $params */
    public function list(int $connectionId, string $level, array $params): array
    {
        $parent = ['campaigns' => null, 'ad-groups' => 'campaign_id', 'ads' => 'ad_group_id'][$level] ?? null;
        $accepted = array_values(array_filter(['limit', 'after', $parent]));
        $unknown = array_diff(array_keys($params), $accepted);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', [(string) reset($unknown) => 'Not a parameter of this list. Valid: ' . implode(', ', $accepted)]);
        }
        $limit = QueryInt::param($params, 'limit', OpenAiAdsCampaigns::PAGE_LIMIT, 1, OpenAiAdsCampaigns::MAX_PAGE_LIMIT);
        $text = static fn (?string $name): ?string => $name !== null && is_string($params[$name] ?? null) && $params[$name] !== '' ? $params[$name] : null;
        foreach (array_filter([$parent, 'after']) as $name) {
            if (isset($params[$name]) && !is_string($params[$name])) {
                throw new ValidationException('Invalid parameter', [$name => 'Must be text.']);
            }
        }
        $page = $this->answering(fn (): ?array => $this->campaigns->list($this->userId, $connectionId, $level, $text($parent), $limit, $text('after')))
            ?? throw self::notFound($connectionId);

        return ['data' => $page['data'], 'meta' => ['has_more' => $page['has_more'], 'after' => $page['after']]];
    }

    public function get(int $connectionId, string $level, string $objectId): array
    {
        return ['data' => $this->answering(fn (): ?array => $this->campaigns->get($this->userId, $connectionId, $level, $objectId)) ?? throw self::notFound($connectionId)];
    }

    /** @return array{status: ?string, bid: array<string, mixed>} OpenAiAdsCampaigns::groupBid() */
    public function groupBid(int $connectionId, string $adGroupId): array
    {
        return $this->answering(fn (): ?array => $this->campaigns->groupBid($this->userId, $connectionId, $adGroupId)) ?? throw self::notFound($connectionId);
    }

    /** @param array<string, mixed> $payload */
    public function setStatus(int $connectionId, string $level, string $objectId, string $action, array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a ' . $action);

        return ['data' => $this->answering(fn (): ?array => $this->campaigns->setStatus($this->userId, $connectionId, $level, $objectId, $action, $dryRun)) ?? throw self::notFound($connectionId)];
    }

    /** @param array<string, mixed> $payload */
    public function setTemplate(int $connectionId, string $level, string $objectId, array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, ['template'], 'a tracking template');
        $template = $payload['template'] ?? null;
        if ($template !== null && !is_string($template)) {
            throw new ValidationException('Validation failed', ['template' => 'A query string, or leave it out for the generic ChatGPT Ads template (not a tracker\'s own).']);
        }

        return ['data' => $this->answering(fn (): ?array => $this->campaigns->setTemplate($this->userId, $connectionId, $level, $objectId, $template, $dryRun)) ?? throw self::notFound($connectionId)];
    }

    /** @param array<string, mixed> $payload */
    public function attachEventSettings(int $connectionId, string $campaignId, array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, ['event_setting_ids'], 'event settings to attach');
        PayloadKeys::refuse(PayloadKeys::valueListErrors(
            $payload,
            'event_setting_ids',
            'event setting ids (ces_…)',
            static fn (mixed $id): ?string => is_string($id) ? null : 'must be an event setting id (ces_…), as text'
        ));
        $ids = $payload['event_setting_ids'] ?? [];
        if (count($ids) > 50) {
            throw new ValidationException('Validation failed', ['event_setting_ids' => 'At most 50 at a time; leave it out for the ones setup made.']);
        }

        return ['data' => $this->answering(fn (): ?array => $this->campaigns->attachEventSettings($this->userId, $connectionId, $campaignId, $ids, $dryRun)) ?? throw self::notFound($connectionId)];
    }

    /**
     * Replace an ad group's context hints: `hints`, and for the write `expected`, the list the dry run answered.
     *
     * @param array<string, mixed> $payload
     */
    public function setHints(int $connectionId, string $adGroupId, array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, ['hints', 'expected'], 'context hints');
        if (!array_key_exists('hints', $payload) || $payload['hints'] === null) {
            throw new ValidationException('Validation failed', ['hints' => 'Required: the full list of context hints the ad group should have.']);
        }
        $text = static fn (mixed $hint): ?string => is_string($hint) ? null : 'must be a context hint, as text';
        PayloadKeys::refuse([
            ...PayloadKeys::valueListErrors($payload, 'hints', 'context hints (text)', $text),
            ...PayloadKeys::valueListErrors($payload, 'expected', 'context hints (text), as the dry run answers them', $text),
        ]);

        return ['data' => $this->answering(fn (): ?array => $this->campaigns->setHints($this->userId, $connectionId, $adGroupId, $payload['hints'], $payload['expected'] ?? null, $dryRun)) ?? throw self::notFound($connectionId)];
    }

    /**
     * Set an ad group's Target CPA: `target` as text in the ad account's currency, `switch_strategy` true to move an
     * ad group on another bid strategy to Target CPA.
     *
     * @param array<string, mixed> $payload
     */
    public function setTarget(int $connectionId, string $adGroupId, array $payload, bool $dryRun, ?int $checkedTargetMicros = null): array
    {
        PayloadKeys::refuseUnknown($payload, ['target', 'switch_strategy'], 'a target');
        $switch = $payload['switch_strategy'] ?? false;
        if (!is_bool($switch)) {
            throw new ValidationException('Validation failed', ['switch_strategy' => 'true or false: true moves an ad group on another bid strategy to Target CPA.']);
        }
        if (!array_key_exists('target', $payload)) {
            throw new ValidationException('Validation failed', ['target' => 'Required: the target cost per conversion as text, such as "42.50".']);
        }

        return ['data' => $this->answering(fn (): ?array => $this->campaigns->setTarget(
            $this->userId, $connectionId, $adGroupId, is_string($payload['target']) ? $payload['target'] : '', $switch, $dryRun, $checkedTargetMicros
        )) ?? throw self::notFound($connectionId)];
    }

    /**
     * Create an ad group for one theme in a campaign (OpenAiAdsCampaigns::createAdGroup()).
     *
     * @param array<string, mixed> $payload
     */
    public function createAdGroup(int $connectionId, string $campaignId, array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, ['name', 'hints', 'theme', 'like_ad_group', 'template', 'target', 'status'], 'a new ad group');
        $errors = [];
        foreach (['name', 'theme', 'like_ad_group'] as $field) {
            if (!is_string($payload[$field] ?? null)) {
                $errors[$field] = 'Required, as text.';
            }
        }
        $errors += PayloadKeys::valueListErrors($payload, 'hints', 'context hints (text)', static fn (mixed $hint): ?string => is_string($hint) ? null : 'must be a context hint, as text');
        if (!array_key_exists('hints', $payload) || $payload['hints'] === null) {
            $errors['hints'] = 'Required: the context hints of the theme, as a list.';
        }
        foreach (['template', 'target', 'status'] as $field) {
            if (array_key_exists($field, $payload) && $payload[$field] !== null && !is_string($payload[$field])) {
                $errors[$field] = 'Text, or leave it out.';
            }
        }
        PayloadKeys::refuse($errors);
        $spec = [
            'name' => $payload['name'],
            'hints' => $payload['hints'],
            'theme' => $payload['theme'],
            'like' => $payload['like_ad_group'],
            'template' => $payload['template'] ?? null,
            'target' => $payload['target'] ?? null,
            'status' => $payload['status'] ?? 'paused',
        ];

        return ['data' => $this->answering(fn (): ?array => $this->campaigns->createAdGroup($this->userId, $connectionId, $campaignId, $spec, $dryRun)) ?? throw self::notFound($connectionId)];
    }

    /** @param array{change_id: string, preview: array<string, mixed>|null} $approval */
    public function applyAdGroupPreview(int $connectionId, string $campaignId, array $approval): array
    {
        return ['data' => $this->answering(fn (): ?array => $this->campaigns->applyAdGroupPreview(
            $this->userId,
            $connectionId,
            $campaignId,
            $approval['preview'],
            $approval['change_id']
        )) ?? throw self::notFound($connectionId)];
    }

    /** @param array<string, mixed> $params */
    public function spend(int $connectionId, array $params): array
    {
        $unknown = array_diff(array_keys($params), ['since', 'until']);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', [(string) reset($unknown) => 'Not a parameter of spend. Valid: since, until']);
        }
        $day = static function (string $name) use ($params): ?string {
            if (!array_key_exists($name, $params) || $params[$name] === '') {
                return null;
            }
            if (!is_string($params[$name])) {
                throw new ValidationException('Invalid parameter', [$name => 'A date, YYYY-MM-DD.']);
            }

            return $params[$name];
        };

        return ['data' => $this->answering(fn (): ?array => $this->campaigns->spend($this->userId, $connectionId, $day('since'), $day('until'), time())) ?? throw self::notFound($connectionId)];
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function answering(callable $call): mixed
    {
        try {
            return $call();
        } catch (AdPlatformUnavailable $e) {
            throw UpstreamUnavailableException::forAdPlatform($e, OpenAiAdsConnections::PLATFORM);
        } catch (AdConnectionInputException $e) {
            throw match ($e->platform) {
                AdvertiserAnswer::NOT_FOUND => new NotFoundException($e->getMessage(), $e),
                // OpenAI's own refusal of the request (a 400 or 409): its decision, not a field of this request.
                AdvertiserAnswer::REFUSED => new ConflictException($e->getMessage(), ['upstream' => OpenAiAdsConnections::PLATFORM, 'reason' => 'refused'], $e),
                // OpenAI's object changed since the change was made: make it again from what is there now.
                OpenAiAdsCampaigns::STALE => new ConflictException($e->getMessage(), ['field' => $e->field, 'reason' => 'stale'], $e),
                default => new ValidationException($e->getMessage(), [$e->field => $e->getMessage()], $e),
            };
        }
    }

    private static function notFound(int $id): NotFoundException
    {
        return new NotFoundException('Ad connection ' . $id . ' not found; p202 ad-connection list shows yours.');
    }
}
