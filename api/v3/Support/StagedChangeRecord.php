<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\TooManyRequestsException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Prosper202\AgentGuard\RouteTool;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsCampaigns;
use Prosper202\Ltv\OfferPoolPolicy;

/**
 * The record a staged change is about, read now, in the proposer's account
 * and with the reader's own permissions: through the API's own GET (a
 * delete's through its dry run, which says what else goes; a ChatGPT Ads
 * write's through its dry run, which asks OpenAI; a strategy's through its
 * own, which checks it as the save does).
 *
 * state: 'read'; 'new' for a write that makes a record; 'gone' when there is
 * none any more; 'unavailable' when it could not be read, with a note saying
 * why. A failed database read is none of these: it throws.
 */
final class StagedChangeRecord
{
    /** The dry runs that say what would change; every other route's record is read with a GET. */
    private const DRY_RUN_PATHS = '#^/ad-connections/[^/]+/(campaigns|ad-groups|ads)/[^/]+/(pause|activate|template|event-settings|hints|target)$#D';

    /** Applying one sends the body its saved preview has (OpenAiAdsCampaigns::applyAdGroupPreview()). */
    private const AD_GROUP_CREATE = '#^/ad-connections/[^/]+/campaigns/[^/]+/ad-groups$#D';

    private const STRATEGY_PATHS = '#^/destinations/[^/]+/strategy$#D';

    /** The dry run of these names the split test, and each version's weight before and after. */
    private const WINNER_PATHS = '#^/(landing-pages/[^/]+|rotators/[^/]+/rules/[^/]+)/split-test/winner$#D';

    private const UNDO_PATHS = '#^/conversions/uploads/[^/]+/undo$#D';

    private const MERGE_PATHS = '#^/ltv/(customers|companies)/[^/]+/merge$#D';

    /** @var array<string, ?string> */
    private array $names = [];

    /**
     * @param \Closure(string, string, array<string, mixed>, 'get'|'delete_preview'|'dry_run'|'plan'): mixed $read
     *        runs one read in the proposer's account, the route's own checks first, and answers its `data`;
     *        null for a path no route serves
     */
    public function __construct(private readonly Auth $auth, private readonly \Closure $read)
    {
    }

    /**
     * @param array<string, mixed> $change the stored change
     * @return array{state: string, record: mixed, note: ?string, changes: array<string, mixed>, also: mixed, planned: ?array<string, mixed>, refused: ?string}
     */
    public function read(array $change): array
    {
        $method = strtoupper((string) ($change['method'] ?? ''));
        $path = (string) ($change['path'] ?? '');
        $payload = is_array($change['payload'] ?? null) ? $change['payload'] : [];
        $words = StagedChangeReview::describe($method, $path);
        if ($words === null) {
            return self::answer('unavailable', null, 'This server no longer knows this kind of change.');
        }
        $area = Auth::scopeAreaForPath($path);
        if ($area === null || !$this->auth->hasScope($area . ':read')) {
            return self::answer('unavailable', null, 'This API key may not read the record.');
        }
        try {
            if ($method === 'DELETE') {
                $preview = ($this->read)('DELETE', $path, [], 'delete_preview');
                if (is_array($preview)) {
                    return self::answer('read', $preview['record'] ?? $preview['goal'] ?? null, self::said($preview), [], [
                        'cascade' => $preview['cascade'] ?? [],
                        'in_use_by' => $preview['in_use_by'] ?? [],
                    ]);
                }
            }
            if ($method === 'POST' && preg_match(self::DRY_RUN_PATHS, $path) === 1) {
                $preview = ($this->read)($method, $path, $payload, 'dry_run');
                if (is_array($preview)) {
                    return self::answer('read', $preview['record'] ?? null, null, self::adChange($preview), refused: self::staleHints($preview, $payload));
                }
            }
            if ($method === 'POST' && preg_match(self::AD_GROUP_CREATE, $path) === 1) {
                $create = $change['preview']['create'] ?? null;

                if (!is_array($create)) {
                    return self::answer('new', null, null, refused: 'This proposal has no saved preview of the ad group, so it cannot be applied. Propose it again.');
                }
                $account = ($this->read)('GET', substr($path, 0, (int) strpos($path, '/campaigns/')), [], 'get')['account'] ?? [];

                return self::answer('new', null, null, self::newAdGroup($create, $payload, (string) ($account['currency'] ?? '')), refused:
                    ($account['id'] ?? null) === ($change['preview']['account_ref'] ?? null) ? null
                        : 'The connection now reaches another ad account than the one this was proposed for, so it cannot be applied. Propose it again.');
            }
            if ($method === 'POST' && preg_match(self::STRATEGY_PATHS, $path) === 1) {
                $preview = ($this->read)($method, $path, $payload, 'dry_run');
                if (is_array($preview)) {
                    $change = $preview['change'];
                    // When it is turned on: now, at every read, and at the apply.
                    foreach (['from', 'to'] as $side) {
                        if (is_array($change['optimize'][$side])) {
                            unset($change['optimize'][$side]['since']);
                        }
                    }

                    return self::answer('read', $preview['record'], null, $change);
                }
            }
            if ($method === 'POST' && preg_match(self::WINNER_PATHS, $path) === 1) {
                $preview = ($this->read)($method, $path, $payload, 'dry_run');
                if (is_array($preview)) {
                    $weights = static fn (string $side): string => implode(', ', array_map(
                        static fn (array $version): string => $version['name'] . ' ' . $version[$side],
                        $preview['weights']
                    ));

                    return self::answer('read', $preview['test'], $preview['message'], ['weights' => ['from' => $weights('from'), 'to' => $weights('to')]]);
                }
            }
            if ($method === 'POST' && preg_match(self::UNDO_PATHS, $path) === 1) {
                $preview = ($this->read)($method, $path, $payload, 'dry_run');
                if (is_array($preview)) {
                    $sums = implode(', ', array_map(
                        static fn (array $sum): string => $sum['amount'] . ' ' . ($sum['currency'] ?? '(no currency)'),
                        $preview['amounts']
                    ));

                    return self::answer('read', $preview['batch'], $sums === '' ? null : 'The conversions it deletes are worth ' . $sums . '.', [], ['cascade' => [
                        ['resource' => 'conversions', 'count' => $preview['would_remove']],
                        ['resource' => 'clicks', 'count' => $preview['clicks'], 'effect' => 'revalued'],
                        ['resource' => 'conversions', 'count' => $preview['reversals_stop_netting'], 'effect' => 'reversal_stops_netting'],
                        ['resource' => 'notifications', 'count' => $preview['postbacks_cancelled'], 'effect' => 'postback_cancelled'],
                        ['resource' => 'notifications', 'count' => $preview['postbacks_retracted'], 'effect' => 'postback_retracted'],
                    ]]);
                }
            }
            if ($method === 'POST' && preg_match(self::MERGE_PATHS, $path, $m) === 1) {
                $kind = $m[1] === 'customers' ? 'customer' : 'company';
                $source = "source_{$kind}_id";
                [$planned, $refused] = $this->plan($method, $path, $payload);
                $merged = $planned['merged'] ?? null;
                $name = is_array($merged) ? StagedChangeReview::nameOf($merged) : null;
                $id = '#' . (is_scalar($payload[$source] ?? null) ? $payload[$source] : '?');
                $named = $name === null ? $id : "$name ($id)";
                // A company merged is deleted; a customer stays, marked as merged.
                $also = $kind === 'company' && $merged !== null ? ['left_out' => ['companies' => [$named]]] : null;

                return self::answer('read', $planned['into'] ?? null, null, [$source => ['from' => null, 'to' => $named]], $also, refused: $refused);
            }
            if ($words['read'] === null) {
                [$planned, $refused] = $this->plan($method, $path, $payload);

                return self::answer('new', null, null, planned: $planned, refused: $refused);
            }
            $data = ($this->read)('GET', $words['read'], [], 'get');
            if ($data === null) {
                return self::answer('unavailable', null, 'This server has no way to read the record.');
            }
            if ($words['pick'] !== null) {
                $data = self::pick($data, $words['pick'][0], $words['pick'][1]);
                if ($data === null) {
                    return self::answer('gone', null, null);
                }
            }

            [$planned, $refused] = $method === 'DELETE' ? [null, null] : $this->plan($method, $path, $payload);

            [$what, $leftOut] = $planned === null ? ['', []] : self::leftOut($method, $path, $data, $planned);
            $reviewed = $change['preview']['removes'] ?? null;
            if ($refused === null && is_array($reviewed) && array_diff(array_keys($leftOut), $reviewed) !== []) {
                // As the apply answers it (AgentRemovals::refuseLeftOut()).
                $refused = 'It would also remove what was added since it was proposed. Propose it again.';
            }

            return self::answer('read', $data, null, also: $leftOut === [] ? null : ['left_out' => [$what => $leftOut]], planned: $planned, refused: $refused);
        } catch (NotFoundException) {
            return self::answer('gone', null, null);
        } catch (AuthException $e) {
            if ($e->getCode() >= 500) {
                throw $e;
            }

            return self::answer('unavailable', null, 'Your role may not read the record: ' . $e->getMessage());
        } catch (UpstreamUnavailableException | TooManyRequestsException | ConflictException | ValidationException $e) {
            return self::answer('unavailable', null, $e->getMessage());
        }
    }

    /**
     * What a write that replaces a whole set removes by leaving it out: its
     * kind, and the names by what the proposal's preview calls each.
     *
     * @param array<array-key, mixed> $record
     * @param array<string, mixed> $planned
     * @return array{0: string, 1: array<array-key, string>}
     */
    private static function leftOut(string $method, string $path, array $record, array $planned): array
    {
        if (RouteTool::isRuleSet($method, $path)) {
            $names = [];
            foreach ($record['rules'] as $rule) {
                $names[(int) $rule['id']] = $rule['rule_name'] . ' (#' . $rule['id'] . ')';
            }

            return ['rules', array_diff_key($names, array_flip(array_column($planned['rules'], 'id')))];
        }
        if ($path === '/ltv/offer-pools') {
            $names = OfferPoolPolicy::leftOut($record['policy'], $planned['policy']);

            return ['offer pools and rules', array_combine($names, $names)];
        }

        return ['', []];
    }

    /**
     * What a ChatGPT Ads dry run says would change, as now and after: hints
     * as whole lists, and a target as an amount rather than its millionths.
     *
     * @param array<string, mixed> $preview
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private static function adChange(array $preview): array
    {
        $change = is_array($preview['change'] ?? null) ? $preview['change'] : [];
        if (isset($change['context_hints']['added'], $change['context_hints']['removed'])) {
            $had = array_values((array) $preview['expected']);
            $change['context_hints'] = ['from' => $had, 'to' => [...array_values(array_diff($had, $change['context_hints']['removed'])), ...$change['context_hints']['added']]];
        }
        if (isset($change['target_micros'])) {
            $change['target_cpa'] = array_map(self::amount(...), $change['target_micros']);
            unset($change['target_micros']);
        }

        return $change;
    }

    /**
     * Why the apply would refuse a hints change as things stand: it goes
     * through only against the list it was proposed for.
     *
     * @param array<string, mixed> $preview
     * @param array<string, mixed> $payload
     */
    private static function staleHints(array $preview, array $payload): ?string
    {
        if (!isset($preview['change']['context_hints'])) {
            return null;
        }
        if (($payload['expected'] ?? null) === null) {
            return 'This proposal does not say which hints it was made against, so it cannot be applied. Propose it again.';
        }

        return OpenAiAdsCampaigns::sameHints((array) $preview['expected'], $payload['expected']) ? null
            : 'The ad group\'s hints changed at OpenAI since this was proposed, so it cannot be applied. Propose it again from the list it has now.';
    }

    /**
     * @param array<string, mixed> $create the body the apply sends
     * @param array<string, mixed> $payload
     * @return array<string, array{from: null, to: mixed}>
     */
    private static function newAdGroup(array $create, array $payload, string $currency): array
    {
        $bid = is_array($create['bidding_config'] ?? null) ? $create['bidding_config'] : [];
        $sent = [
            'name' => $create['name'] ?? null,
            'campaign_id' => $create['campaign_id'] ?? null,
            'like_ad_group' => $payload['like_ad_group'] ?? null,
            'status' => $create['status'] ?? null,
            'context_hints' => $create['context_hints'] ?? null,
            'billing_event_type' => $bid['billing_event_type'] ?? null,
            'strategy' => $bid['strategy'] ?? 'automatic',
            'currency' => $currency,
            ($bid['strategy'] ?? null) === 'target_cpa' ? 'target_cpa' : 'target_bid' => self::amount($bid['target_micros'] ?? null),
            'max_bid' => self::amount($bid['max_bid_micros'] ?? null),
            'custom_audience_bid_multipliers' => $bid['custom_audience_bid_multipliers'] ?? null,
            'query_string_template' => $create['landing_page_configuration']['query_string_template'] ?? null,
        ];

        return array_map(static fn (mixed $to): array => ['from' => null, 'to' => $to], array_filter($sent, static fn (mixed $v): bool => !in_array($v, [null, [], ''], true)));
    }

    private static function amount(mixed $micros): mixed
    {
        return is_int($micros) ? $micros / 1_000_000 : $micros;
    }

    /**
     * The values the write would store, by the code that would store them,
     * and why it would be refused as things stand. Both null for a route
     * that has no plan: its values are taken as sent.
     *
     * @param array<string, mixed> $payload
     * @return array{0: ?array<string, mixed>, 1: ?string}
     */
    private function plan(string $method, string $path, array $payload): array
    {
        try {
            $planned = ($this->read)($method, $path, $payload, 'plan');

            return [is_array($planned) ? $planned : null, null];
        } catch (AuthException $e) {
            if ($e->getCode() >= 500) {
                throw $e;
            }
            $why = $e->getMessage();
        } catch (NotFoundException | ConflictException $e) {
            $why = $e->getMessage();
        } catch (ValidationException $e) {
            $why = $e->getMessage();
            foreach ($e->getFieldErrors() as $field => $message) {
                $why = ($why === 'Validation failed' ? '' : rtrim($why, '.') . '; ') . $field . ': ' . $message;
            }
        }

        return [null, rtrim($why, '.') . '.'];
    }

    /**
     * The name of the proposer's record at $path, or null when it is not
     * theirs, not readable or has none. A role is read from the list of
     * them: `/users/roles#<id>`.
     */
    public function nameAt(string $path): ?string
    {
        if (array_key_exists($path, $this->names)) {
            return $this->names[$path];
        }
        $area = Auth::scopeAreaForPath($path);
        $name = null;
        if ($area !== null && $this->auth->hasScope($area . ':read')) {
            try {
                [$from, $role] = explode('#', $path, 2) + [1 => null];
                $data = ($this->read)('GET', $from, [], 'get');
                if ($role !== null) {
                    $data = ['name' => self::pick($data, 'role_id', $role)['role_name'] ?? null];
                }
                $name = is_array($data) ? StagedChangeReview::nameOf($data) : null;
            } catch (NotFoundException) {
                $name = null;
            } catch (AuthException $e) {
                if ($e->getCode() >= 500) {
                    throw $e;
                }
            }
        }

        return $this->names[$path] = $name;
    }

    /**
     * What a delete's preview says in words, and that it would be refused:
     * why, or what still uses the record.
     *
     * @param array<array-key, mixed> $preview
     */
    private static function said(array $preview): ?string
    {
        $said = [];
        foreach (['effect', 'note', 'kept'] as $key) {
            if (is_string($preview[$key] ?? null) && $preview[$key] !== '') {
                $said[] = rtrim($preview[$key], '.') . '.';
            }
        }
        if (is_string($preview['refused'] ?? null) && $preview['refused'] !== '') {
            $said[] = 'It is refused as things are: ' . rtrim($preview['refused'], '.') . '.';
        }
        $users = [];
        foreach (is_array($preview['blocked_by'] ?? null) ? $preview['blocked_by'] : [] as $kind => $ids) {
            if (is_array($ids) && $ids !== []) {
                $users[] = str_replace('_', ' ', (string) $kind) . ' ' . implode(', ', array_filter($ids, 'is_scalar'));
            }
        }
        if ($users !== []) {
            $said[] = 'It is refused for as long as these use it: ' . implode('; ', $users) . '.';
        }

        return $said === [] ? null : implode(' ', $said);
    }

    /** @return array<string, mixed>|null */
    private static function pick(mixed $data, string $key, string $value): ?array
    {
        if (is_array($data) && !array_is_list($data) && is_array($data['entries'] ?? null)) {
            $data = $data['entries'];
        }
        foreach (is_array($data) ? $data : [] as $row) {
            if (is_array($row) && isset($row[$key]) && (string) $row[$key] === $value) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $changes
     * @param ?array<string, mixed> $planned
     * @return array{state: string, record: mixed, note: ?string, changes: array<string, mixed>, also: mixed, planned: ?array<string, mixed>, refused: ?string}
     */
    private static function answer(string $state, mixed $record, ?string $note, array $changes = [], mixed $also = null, ?array $planned = null, ?string $refused = null): array
    {
        return ['state' => $state, 'record' => $record, 'note' => $note, 'changes' => $changes, 'also' => $also, 'planned' => $planned, 'refused' => $refused];
    }
}
