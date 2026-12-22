<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

/** Resolve membership first. Ranking can never bring a candidate into scope. */
final class OfferPoolEngine
{
    /** A source-scoped preview returns the complete ranking for that business. */
    private const OVERVIEW_ROWS = 10;
    public const COMPARISON_EXCLUSIONS = 8;
    public const TRANSITION_WINDOW_SECONDS = 365 * 86400;
    private const DEFAULT_OFFER = ['kind' => 'standard', 'requires' => [], 'excludes' => [], 'priority' => 0, 'margin' => 100];

    private array $pools;
    private array $offers;
    private array $hosts = [];
    private array $campaignSelectors = [];
    private array $categorySelectors = [];
    private array $domainSelectors = [];
    private array $aliases = [];
    private array $signals = [];

    public function __construct(array $policy, private readonly array $campaigns)
    {
        $this->pools = array_column($policy['pools'], null, 'id');
        $this->offers = array_column($policy['offers'], null, 'campaign');
        $interned = [];
        foreach ($campaigns as $id => $campaign) {
            // A comparison catalog carries the host instead of the URL; share one string per host.
            $host = $campaign['host'] ?? OfferPoolPolicy::host($campaign['url']);
            $this->hosts[$id] = $interned[$host] ??= $host;
            foreach (['product', 'plan', 'sku'] as $field) {
                $value = $this->offers[$id][$field] ?? '';
                if ($value !== '' && $value !== 0) {
                    $this->aliases[$id][] = "$field:$value";
                }
            }
        }
        foreach ($this->pools as $key => $pool) {
            $signals = [];
            foreach (['products' => 'product', 'plans' => 'plan', 'skus' => 'sku'] as $field => $type) {
                foreach ($pool[$field] as $value) {
                    $signals["$type:$value"] = true;
                }
            }
            // Index only the configured selectors. A domain can grow to
            // thousands of campaigns after publication and match every pool.
            $this->signals[$key] = $signals;
            $this->campaignSelectors[$key] = array_fill_keys($pool['campaigns'], true);
            $this->categorySelectors[$key] = array_fill_keys($pool['categories'], true);
            $this->domainSelectors[$key] = array_fill_keys($pool['domains'], true);
        }
    }

    private function member(string $pool, int $id): bool
    {
        if (!isset($this->campaigns[$id])) {
            return false;
        }
        if (isset($this->campaignSelectors[$pool][$id])
            || isset($this->categorySelectors[$pool][(int) $this->campaigns[$id]['category']])
            || isset($this->domainSelectors[$pool][$this->hosts[$id]])) {
            return true;
        }
        foreach ($this->aliases[$id] ?? [] as $alias) {
            if (isset($this->signals[$pool][$alias])) {
                return true;
            }
        }

        return false;
    }

    /** A shared campaign needs an exact site match that resolves to just one source. */
    public function landingPool(int $campaign, string $landingHost, string $origin): ?string
    {
        if ($campaign <= 0 && $landingHost === '') {
            return null;
        }
        $matches = [];
        foreach ($this->pools as $id => $pool) {
            $domain = in_array($origin, $pool['domains'], true);
            $member = $this->member($id, $campaign);
            if ($campaign > 0 && !$member) {
                continue;
            }
            if ($landingHost !== '' && $origin !== $landingHost) {
                continue;
            }
            if (
                $domain || ($member && !$pool['domains'] && ($landingHost === $origin
                || ($this->hosts[$campaign] ?? null) === $origin))
            ) {
                $matches[] = $id;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** An explicit source comes from Setup, an authenticated caller or a verified landing site. */
    public function sources(array $facts, ?string $source): array
    {
        if ($source !== null) {
            return isset($this->pools[$source]) ? [$source] : [];
        }
        $sources = [];
        $signals = $facts['owned'] + $facts['blocked'];
        $history = $facts['interest'];
        foreach ($signals as $key => $_) {
            if (str_starts_with($key, 'campaign:')) {
                $history[(int) substr($key, 9)] = true;
            }
        }
        foreach ($this->aliases as $id => $aliases) {
            foreach ($aliases as $alias) {
                if (isset($signals[$alias])) {
                    $history[$id] = true;
                    break;
                }
            }
        }
        foreach ($this->pools as $key => $pool) {
            if (array_intersect_key($this->signals[$key], $signals)) {
                $sources[] = $key;
                continue;
            }
            foreach ($history as $id => $_) {
                if ($this->member($key, $id)) {
                    $sources[] = $key;
                    break;
                }
            }
        }

        return $sources;
    }

    /**
     * Return independent decisions for the CRM. A sender must select exactly one context.
     * Cohort comparisons need only each source's winner, totals and sampled exclusions.
     *
     * @param (callable(list<int>, callable(array): void): void)|null $streamPaths
     * @param (callable(string, int): array<int, int>)|null $impressions
     */
    public function rank(
        array $sources,
        array $facts,
        array $sales,
        array $paths,
        int $now,
        bool $comparison = false,
        ?callable $streamPaths = null,
        ?callable $impressions = null
    ): array {
        $decisions = [];
        // A campaign order and its linked plan/product are alternative ways of proving ownership.
        // Expand only one hop so shared products cannot imply ownership of unrelated bundles.
        $owned = $facts['owned'];
        $blocked = $facts['blocked'];
        foreach ($this->aliases as $campaign => $keys) {
            foreach ($keys as $alias) {
                if (isset($facts['owned'][$alias])) {
                    $owned["campaign:$campaign"] = $facts['owned'][$alias];
                }
                if (isset($facts['blocked'][$alias])) {
                    $blocked["campaign:$campaign"] = $facts['blocked'][$alias];
                }
                if (isset($facts['owned']["campaign:$campaign"])) {
                    $owned[$alias] ??= 'purchased';
                }
                if (isset($facts['blocked']["campaign:$campaign"])) {
                    $blocked[$alias] ??= $facts['blocked']["campaign:$campaign"];
                }
            }
        }
        foreach ($sources as $source) {
            $pool = $this->pools[$source];
            $eligible = [];
            $eligibleTotal = 0;
            $winner = null;
            $rejected = [];
            $candidates = [];
            $shown = [];
            $units = [];
            $strengths = [];
            $supports = [];
            $cutoff = $now - $pool['days'] * 86400;
            $counts = !$pool['paused'] && $impressions !== null ? $impressions($source, $cutoff) : null;
            $transitions = array_filter(
                $facts['paid'],
                fn (int $id): bool => $this->member($source, $id),
                ARRAY_FILTER_USE_KEY
            );
            foreach ([$source, ...$pool['allow']] as $to) {
                $target = $this->pools[$to];
                foreach ($this->campaigns as $id => $_) {
                    if (isset($candidates[$id]) || !$this->member($to, $id)) {
                        continue;
                    }
                    $rule = $this->offers[$id] ?? self::DEFAULT_OFFER;
                    $count = $counts !== null ? ($counts[$id] ?? 0) : count(array_filter(
                        $facts['shown'][$source][$id] ?? [],
                        static fn ($time) => $time > $cutoff
                    ));
                    $reason = $this->exclusion($id, $pool, $target, $rule, $owned, $blocked, $count);
                    if ($reason !== null) {
                        $rejected[$id] = $reason;
                        continue;
                    }
                    unset($rejected[$id]);
                    $candidates[$id] = $to;
                    if ($count > 0) {
                        $shown[$id] = $count;
                    }
                    if (($sales[$id]['buyers'] ?? 0) > 0) {
                        $units[$sales[$id]['currency'] ?? ''] = true;
                    }
                }
            }

            // Apply the same scoring rule to every contender, including cross-sells.
            $comparable = count($units) === 1 && preg_match('/^[A-Z]{3}$/D', (string) array_key_first($units));
            unset($counts);
            if ($streamPaths !== null && $pool['mode'] !== 'manual' && $transitions && $candidates) {
                $streamPaths(array_keys($transitions), static function (array $row) use (&$strengths, &$supports, $candidates, $now): void {
                    $id = (int) $row['to_campaign_id'];
                    if (isset($candidates[$id])) {
                        $strength = $strengths[$id] ?? 0.0;
                        $support = $supports[$id] ?? 0;
                        self::addTransition($strength, $support, $row, $now);
                        $strengths[$id] = $strength;
                        $supports[$id] = $support;
                    }
                });
            }
            foreach ($candidates as $id => $to) {
                $campaign = $this->campaigns[$id];
                $rule = $this->offers[$id] ?? self::DEFAULT_OFFER;
                $strength = $strengths[$id] ?? 0.0;
                $support = $supports[$id] ?? 0;
                if ($pool['mode'] !== 'manual') {
                    foreach (array_intersect_key($paths[$id] ?? [], $transitions) as $row) {
                        self::addTransition($strength, $support, $row, $now);
                    }
                }
                $why = $this->score(
                    $pool,
                    $rule,
                    $sales[$id] ?? [],
                    $facts['interest'][$id] ?? 0,
                    $strength,
                    $support,
                    $now,
                    $comparable
                );
                if ($why === null) {
                    $rejected[$id] = 'No recent paid orders, follow-on purchases or direct interest';
                    continue;
                }
                $eligibleTotal++;
                $offer = [
                    'campaign_id' => $id, 'name' => $campaign['name'], 'url' => $campaign['url'] ?? '',
                    'why' => $why + [
                        'pool' => $source, 'destination' => $to, 'destination_name' => $this->pools[$to]['name'],
                        'kind' => $rule['kind'], 'shown' => $shown[$id] ?? 0, 'days' => $pool['days'],
                    ],
                ];
                if ($comparison) {
                    if ($winner === null || self::compareOffers($offer, $winner) < 0) {
                        $winner = $offer;
                    }
                } else {
                    $eligible[] = $offer;
                }
            }
            if (!$comparison) {
                usort($eligible, self::compareOffers(...));
                $winner = array_shift($eligible);
            }
            // Keep the full field in contention, then retain details only for
            // the overview rows. The same catalog can match a hundred pools.
            $limit = count($sources) > 1 ? self::OVERVIEW_ROWS : null;
            $excluded = [];
            foreach (array_slice($rejected, 0, $comparison ? self::COMPARISON_EXCLUSIONS : $limit, true) as $id => $reason) {
                $excluded[] = ['campaign_id' => $id, 'name' => $this->campaigns[$id]['name'], 'reason' => $reason];
            }
            $decisions[$source] = [
                'pool' => $source, 'name' => $pool['name'], 'mode' => $pool['mode'], 'paused' => $pool['paused'],
                'offer' => $winner,
                'alternatives_total' => max(0, $eligibleTotal - 1), 'excluded_total' => count($rejected),
                'alternatives' => array_slice($eligible, 0, $limit),
                'excluded' => $excluded,
            ];
        }

        return $decisions;
    }

    private static function addTransition(float &$strength, int &$support, array $row, int $now): void
    {
        $age = max(0, $now - (int) $row['last_seen_at']);
        if ($age <= self::TRANSITION_WINDOW_SECONDS) {
            $buyers = (int) $row['transition_count'];
            $strength += MysqlRecommendationRepository::wilsonLowerBound($buyers, (int) $row['from_customers']) * (0.5 ** ($age / 15552000));
            $support += $buyers;
        }
    }

    private static function compareOffers(array $a, array $b): int
    {
        return $b['why']['score'] <=> $a['why']['score'] ?: $a['campaign_id'] <=> $b['campaign_id'];
    }

    private function exclusion(
        int $id,
        array $pool,
        array $target,
        array $rule,
        array $owned,
        array $blocked,
        int $count
    ): ?string {
        if ($pool['paused'] || $target['paused']) {
            return 'Pool paused';
        }
        if (in_array($id, $pool['exclude'], true) || in_array($id, $target['exclude'], true)) {
            return 'Excluded by pool';
        }
        if ($rule['kind'] === 'context') {
            return 'Context only';
        }
        if ($this->hosts[$id] === '' || trim($this->campaigns[$id]['name']) === '') {
            return 'Missing name or valid destination';
        }
        foreach (["campaign:$id", ...($this->aliases[$id] ?? [])] as $alias) {
            if (isset($blocked[$alias])) {
                return 'Suppressed after ' . str_replace('_', ' ', $blocked[$alias]);
            }
            if (isset($owned[$alias])) {
                return 'Already owned or subscribed (' . $owned[$alias] . ')';
            }
        }
        foreach ($rule['requires'] as $key) {
            if (!isset($owned[$key]) || isset($blocked[$key]) || $owned[$key] === 'trialing') {
                return 'Missing active prerequisite ' . $key;
            }
        }
        foreach ($rule['excludes'] as $key) {
            if (isset($owned[$key]) || isset($blocked[$key])) {
                return 'Excluded by ' . $key;
            }
        }
        if ($pool['limit'] && $count >= $pool['limit']) {
            return "Frequency limit reached ($count deliveries)";
        }
        if ($pool['mode'] === 'manual' && !$rule['priority']) {
            return 'No manual priority';
        }

        return null;
    }

    /** Priority is deterministic. Evidence scores are rankings, never represented as probabilities. */
    private function score(
        array $pool,
        array $rule,
        array $sales,
        int $last,
        float $strength,
        int $support,
        int $now,
        bool $comparable
    ): ?array {
        $priority = $pool['mode'] === 'automatic' ? 0 : $rule['priority'];
        if ($pool['mode'] === 'manual') {
            return [
                'basis' => 'manual', 'score' => $priority, 'confidence' => 'curated',
                'reason' => "Manual priority $priority",
            ];
        }
        $buyers = (int) ($sales['buyers'] ?? 0);
        $profit = $buyers && $comparable
            ? max(0, (float) $sales['net']) / max(1, (int) $sales['orders']) * $rule['margin'] / 100 : null;
        $evidence = [];
        if (!$buyers && !$strength && !$last && !$priority) {
            return null;
        }
        if ($support) {
            $evidence[] = "$support follow-on purchases";
        }
        if ($last) {
            $evidence[] = 'Recent customer visit';
        }
        if ($buyers) {
            $evidence[] = "$buyers paying customers in 180 days";
        }
        if ($priority) {
            $evidence[] = "Priority $priority";
        }
        $interest = $last ? 0.5 ** (max(0, $now - $last) / (30 * 86400)) : 0;
        $weight = min(1, $strength) * 4 + $interest + min(1, log1p($buyers) / 6);
        $score = $weight * (1 + min(1, log1p($profit ?? 0) / 8)) + $priority / 25;

        return [
            'basis' => $support ? 'transition' : ($last ? 'engagement' : ($buyers ? 'pool_sales' : 'manual')),
            'confidence' => $support >= 10 && $strength >= 0.1 ? 'high'
                : ($support >= 3 || $last ? 'medium' : ($weight ? 'low' : 'curated')),
            'score' => round($score, 6), 'reason' => implode(' · ', $evidence),
            'buyers' => $buyers, 'follow_on' => $support, 'estimated_profit' => $profit === null ? null : round($profit, 2),
            'currency' => $profit === null ? null : $sales['currency'],
        ];
    }
}
